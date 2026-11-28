<?php

namespace Mosparo\Controller\Api\V1\Verification;

use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mosparo\ApiClient\RequestHelper;
use Mosparo\Entity\SubmitToken;
use Mosparo\Helper\ProjectHelper;
use Mosparo\Helper\HmacSignatureHelper;
use Mosparo\Helper\SecurityHelper;
use Mosparo\Helper\StatisticHelper;
use Mosparo\Helper\VerificationHelper;
use Mosparo\Repository\SubmitTokenRepository;
use Mosparo\Util\IpUtil;
use Mosparo\Util\StringUtil;
use Mosparo\Util\TimeUtil;
use Mosparo\Verification\GeneralVerification;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/verification')]
class VerificationApiController extends AbstractController
{
    protected ProjectHelper $projectHelper;

    protected HmacSignatureHelper $hmacSignatureHelper;

    protected VerificationHelper $verificationHelper;

    protected SecurityHelper $securityHelper;

    protected StatisticHelper $statisticHelper;

    public function __construct(ProjectHelper $projectHelper, HmacSignatureHelper $hmacSignatureHelper, VerificationHelper $verificationHelper, SecurityHelper $securityHelper, StatisticHelper $statisticHelper)
    {
        $this->projectHelper = $projectHelper;
        $this->hmacSignatureHelper = $hmacSignatureHelper;
        $this->verificationHelper = $verificationHelper;
        $this->securityHelper = $securityHelper;
        $this->statisticHelper = $statisticHelper;
    }

    #[Route('/verify', name: 'verification_api_verify')]
    public function verify(Request $request, EntityManagerInterface $entityManager, SubmitTokenRepository $submitTokenRepository): Response
    {
        // If there is no active project, we cannot do anything.
        if (!$this->projectHelper->hasActiveProject()) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'No project available.']);
        }

        $activeProject = $this->projectHelper->getActiveProject();

        if (!$request->request->has('submitToken') || !$request->request->has('validationSignature') || !$request->request->has('formSignature')) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                $debugInformation['debugInformation'] = [
                    'reason' => 'required_parameter_missing',
                    'hasSubmitToken' => $request->request->has('submitToken'),
                    'hasValidationSignature' => $request->request->has('validationSignature'),
                    'hasFormSignature' => $request->request->has('formSignature'),
                ];
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Required parameter missing.'] + $debugInformation);
        }

        $submitToken = $submitTokenRepository->findOneBy(['token' => $request->request->getString('submitToken')]);
        if ($submitToken === null || !$submitToken->isValid()) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                if ($submitToken === null) {
                    $debugInformation['debugInformation'] = [
                        'reason' => 'submit_token_not_found',
                    ];
                } else if (!$submitToken->isValid()) {
                    $debugInformation['debugInformation'] = [
                        'reason' => 'submit_token_not_valid',
                    ];
                }
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Submit token not found or not valid.'] + $debugInformation);
        }

        $submission = $submitToken->getLastSubmission();
        if (!$submission || !$submission->getValidationToken()) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                $debugInformation['debugInformation'] = [
                    'reason' => (!$submission) ? 'submission_not_found' : 'validation_token_missing',
                ];
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Submission does not exist.'] + $debugInformation);
        }

        $requestData = $request->request->all();
        $formData = $requestData['formData'] ?? [];
        if (!is_array($formData)) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                $debugInformation['debugInformation'] = [
                    'reason' => 'form_data_invalid',
                ];
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Form data invalid.'] + $debugInformation);
        }

        // Mark the submit token as verified with a conditional update to prevent a race condition
        $verifiedAt = new DateTime();
        $affectedRows = $entityManager->createQueryBuilder()
            ->update(SubmitToken::class, 'st')
            ->set('st.verifiedAt', ':verifiedAt')
            ->where('st.id = :id')
            ->andWhere('st.verifiedAt IS NULL')
            ->setParameter('verifiedAt', $verifiedAt)
            ->setParameter('id', $submitToken->getId())
            ->getQuery()
            ->execute();

        if ($affectedRows === 0) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                $debugInformation['debugInformation'] = [
                    'reason' => 'submit_token_not_valid',
                ];
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Submit token not found or not valid.'] + $debugInformation);
        }

        $submitToken->setVerifiedAt($verifiedAt);
        $submission->setVerifiedAt($verifiedAt);

        $requestHelper = new RequestHelper($activeProject->getPublicKey(), $activeProject->getPrivateKey());
        $formSignature = $requestHelper->createFormDataHmacHash($formData);
        if (!hash_equals($formSignature, $request->request->getString('formSignature'))) {
            $submission->setValid(false);

            $issue = [
                'error' => true,
                'errorMessage' => 'Verification failed.',
                'debugInformation' => [
                    'reason' => 'form_data_signature_invalid',
                    'expectedSignature' => StringUtil::obfuscateString($formSignature),
                    'receivedSignature' => $request->request->getString('formSignature'),
                    'signaturePayload' => $formData,
                ],
            ];

            $submission->addIssue($issue);

            $entityManager->flush();

            $this->statisticHelper->increaseDayStatisticForSubmission($submission);

            if (!$activeProject->isApiDebugMode()) {
                unset($issue['debugInformation']);
            }

            return new JsonResponse($issue);
        }

        if ($activeProject->isMetadataAllowed() && $request->request->has('metadata')) {
            $metadata = json_decode($request->request->getString('metadata'), true);
            if (is_array($metadata)) {
                $submission->appendData([
                    'metadata' => $metadata,
                ]);
            }
        }

        $responseMetadata = ($activeProject->isMetadataReturned()) ? ['metadata' => $submission->getData()['metadata'] ?? []] : [];

        // Get the client IP address
        $clientIpAddress = $submission->getDataValue('client', 'ipAddress');
        if (!$clientIpAddress) {
            $clientIpAddress = null;
        }

        // Determine the security settings
        [$securitySettings, $securityGuideline] = $this->securityHelper->determineSecuritySettings($clientIpAddress, $submitToken->getFormOriginData());
        $isIpOnAllowList = IpUtil::isIpOnAllowList($clientIpAddress, $securitySettings);

        // Check if the minimum time functionality is active and if the time difference is bigger than the minimum time.
        if ($securitySettings['minimumTimeActive'] && !$isIpOnAllowList) {
            $minimumTimeSeconds = $securitySettings['minimumTimeSeconds'];
            $seconds = TimeUtil::getDifferenceInSeconds($submission->getSubmitToken()->getCreatedAt(), $submission->getVerifiedAt());

            $minimumTimeGv = new GeneralVerification(
                GeneralVerification::MINIMUM_TIME,
                ($seconds >= $minimumTimeSeconds),
                ['seconds' => $seconds, 'minimumTimeSeconds' => $minimumTimeSeconds]
            );
            $submission->addGeneralVerification($minimumTimeGv);

            if (!$minimumTimeGv->isValid()) {
                $submission->setValid($minimumTimeGv->isValid());

                $issue = array_merge([
                    'error' => true,
                    'errorMessage' => 'Verification failed.',
                    'debugInformation' => [
                        'reason' => 'minimum_time_invalid',
                        'minimumTimeExpected' => $minimumTimeSeconds,
                        'minimumTimeElapsed' => $seconds,
                    ],
                ], $responseMetadata);

                $submission->addIssue($issue);

                $entityManager->flush();

                $this->statisticHelper->increaseDayStatisticForSubmission($submission);

                if (!$activeProject->isApiDebugMode()) {
                    unset($issue['debugInformation']);
                }

                return new JsonResponse($issue);
            }
        }

        $validationSignature = $this->hmacSignatureHelper->createSignature($submission->getValidationToken(), $activeProject->getPrivateKey());
        if (!hash_equals($validationSignature, $request->request->getString('validationSignature'))) {
            $submission->setValid(false);

            $issue = array_merge([
                'error' => true,
                'errorMessage' => 'Verification failed.',
                'debugInformation' => [
                    'reason' => 'validation_signature_invalid',
                    'expectedSignature' => StringUtil::obfuscateString($validationSignature),
                    'receivedSignature' => $request->request->getString('validationSignature'),
                    'signaturePayload' => $submission->getValidationToken(),
                ],
            ], $responseMetadata);

            $submission->addIssue($issue);

            $entityManager->flush();

            $this->statisticHelper->increaseDayStatisticForSubmission($submission);

            if (!$activeProject->isApiDebugMode()) {
                unset($issue['debugInformation']);
            }

            return new JsonResponse($issue);
        }

        $verificationSignature = '';
        $verificationResult = $this->verificationHelper->verifyFormData($submission, $formData);
        if ($verificationResult['valid']) {
            // Check for equal form submission, if the security feature is enabled
            if ($securitySettings['equalSubmissionsActive'] && !$isIpOnAllowList) {
                $allowedNumberOfEqualSubmissions = $securitySettings['equalSubmissionsNumberOfEqualSubmissions'];
                $actualNumberOfEqualSubmissions = $this->securityHelper->countEqualSubmissions(
                    $submission->getSignature(),
                    $securitySettings['equalSubmissionsTimeFrame'],
                    $securitySettings['equalSubmissionsBasedOnIpAddress'],
                    $clientIpAddress
                );

                $equalSubmissionsGv = new GeneralVerification(
                    GeneralVerification::EQUAL_SUBMISSIONS,
                    ($actualNumberOfEqualSubmissions <= $allowedNumberOfEqualSubmissions),
                    ['allowed' => $allowedNumberOfEqualSubmissions, 'actual' => $actualNumberOfEqualSubmissions]
                );
                $submission->addGeneralVerification($equalSubmissionsGv);

                if (!$equalSubmissionsGv->isValid()) {
                    $submission->setValid($equalSubmissionsGv->isValid());

                    $issue = array_merge([
                        'error' => true,
                        'errorMessage' => 'Verification failed.',
                        'debugInformation' => [
                            'reason' => 'too_many_equal_submissions',
                            'allowedNumberOfEqualSubmissions' => $allowedNumberOfEqualSubmissions,
                            'actualNumberOfEqualSubmissions' => $actualNumberOfEqualSubmissions,
                        ],
                    ], $responseMetadata);

                    $submission->addIssue($issue);

                    $entityManager->flush();

                    $this->statisticHelper->increaseDayStatisticForSubmission($submission);

                    if (!$activeProject->isApiDebugMode()) {
                        unset($issue['debugInformation']);
                    }

                    return new JsonResponse($issue);
                }
            }

            $validationSignature = $requestHelper->createHmacHash($submission->getValidationToken());
            $verificationSignature = $requestHelper->createHmacHash($validationSignature . $formSignature);

            // This logic ensures that even if silent mode is enabled, the submission cannot be valid if it is spam.
            $submission->setValid(!$submission->isSpam());
        } else {
            $submission->setValid(false);
        }

        $entityManager->flush();

        $this->statisticHelper->increaseDayStatisticForSubmission($submission);

        $additionalData = [];
        if ($activeProject->isSpamDataReturned()) {
            $minimumTimeData = [];
            $minimumTimeGv = $submission->getGeneralVerification(GeneralVerification::MINIMUM_TIME);
            if ($minimumTimeGv) {
                $minimumTimeData['minimumTimeData'] = $minimumTimeGv->getData();
            }

            $equalSubmissionsData = [];
            $equalSubmissionsGv = $submission->getGeneralVerification(GeneralVerification::EQUAL_SUBMISSIONS);
            if ($equalSubmissionsGv) {
                $equalSubmissionsData['equalSubmissionsData'] = $equalSubmissionsGv->getData();
            }

            $additionalData['spamData'] = array_merge([
                'spamRating' => $submission->getSpamRating(),
                'spamDetectionRating' => $submission->getSpamDetectionRating(),
                'isSpam' => $submission->isSpam(),
                'isValid' => $submission->isValid(),
                'submittedAt' => $submission->getSubmittedAt()->format(DateTimeInterface::ATOM),
                'verifiedAt' => $submission->getVerifiedAt()->format(DateTimeInterface::ATOM),
            ], $minimumTimeData, $equalSubmissionsData);
        }

        if ($securityGuideline) {
            $additionalData['securityGuideline'] = $securityGuideline->getName();
        }

        return new JsonResponse(array_merge([
            'valid' => $submission->isValid(),
            'verificationSignature' => $verificationSignature,
            'verifiedFields' => $verificationResult['verifiedFields'],
            'issues' => $verificationResult['issues'],
            'formOriginData' => $submitToken->getFormOriginData(),
        ], $responseMetadata, $additionalData));
    }

    #[Route('/store-metadata', name: 'verification_api_store_metadata')]
    public function storeMetadata(Request $request, EntityManagerInterface $entityManager, SubmitTokenRepository $submitTokenRepository): Response
    {
        // If there is no active project, we cannot do anything.
        if (!$this->projectHelper->hasActiveProject()) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'No project available.']);
        }

        $activeProject = $this->projectHelper->getActiveProject();

        if (!$activeProject->isMetadataAllowed()) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Metadata is not allowed in this project.']);
        }

        if (!$request->request->has('submitToken') || !$request->request->has('validationSignature')) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                $debugInformation['debugInformation'] = [
                    'reason' => 'required_parameter_missing',
                    'hasSubmitToken' => $request->request->has('submitToken'),
                    'hasValidationSignature' => $request->request->has('validationSignature'),
                ];
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Required parameter missing.'] + $debugInformation);
        }

        $submitToken = $submitTokenRepository->findOneBy(['token' => $request->request->getString('submitToken')]);
        if ($submitToken === null) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                if ($submitToken === null) {
                    $debugInformation['debugInformation'] = [
                        'reason' => 'submit_token_not_found',
                    ];
                } else if (!$submitToken->isValid()) {
                    $debugInformation['debugInformation'] = [
                        'reason' => 'submit_token_not_valid',
                    ];
                }
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Submit token not found or not valid.'] + $debugInformation);
        }

        $submission = $submitToken->getLastSubmission();
        if (!$submission || !$submission->getValidationToken()) {
            // Prepare the API debug data
            $debugInformation = [];
            if ($activeProject->isApiDebugMode()) {
                $debugInformation['debugInformation'] = [
                    'reason' => (!$submission) ? 'submission_not_found' : 'validation_token_missing',
                ];
            }

            return new JsonResponse(['error' => true, 'errorMessage' => 'Submission does not exist.'] + $debugInformation);
        }

        $validationSignature = $this->hmacSignatureHelper->createSignature($submission->getValidationToken(), $activeProject->getPrivateKey());
        if (!hash_equals($validationSignature, $request->request->getString('validationSignature'))) {
            $responseData = [
                'error' => true,
                'errorMessage' => 'Validation signature invalid.',
            ];

            if ($activeProject->isApiDebugMode()) {
                $responseData['debugInformation'] = [
                    'reason' => 'validation_signature_invalid',
                    'expectedSignature' => StringUtil::obfuscateString($validationSignature),
                    'receivedSignature' => $request->request->getString('validationSignature'),
                    'signaturePayload' => $submission->getValidationToken(),
                ];
            }

            return new JsonResponse($responseData);
        }

        $metadata = json_decode($request->request->getString('metadata'), true);
        if (is_array($metadata)) {
            $submission->appendData([
                'metadata' => $metadata,
            ]);
        }

        $entityManager->flush();

        return new JsonResponse([
            'result' => true,
        ]);
    }
}
