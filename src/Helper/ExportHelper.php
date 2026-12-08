<?php

namespace Mosparo\Helper;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\Project;
use Mosparo\Entity\Rule;
use Mosparo\Entity\RulePackage;
use Mosparo\Entity\SecurityGuideline;
use Mosparo\Entity\SubmissionRule;
use Mosparo\Entity\Translation;
use Mosparo\Exception\ExportException;
use Mosparo\Specifications\Specifications;
use Symfony\Component\String\Slugger\SluggerInterface;

class ExportHelper
{
    protected EntityManagerInterface $entityManager;

    protected ProjectHelper $projectHelper;

    protected SluggerInterface $slugger;

    public function __construct(EntityManagerInterface $entityManager, ProjectHelper $projectHelper, SluggerInterface $slugger)
    {
        $this->entityManager = $entityManager;
        $this->projectHelper = $projectHelper;
        $this->slugger = $slugger;
    }

    public function generateFileName(Project $project): string
    {
        $projectName = $this->slugger->slug($project->getName());
        $fileName = 'export-' . $projectName . '-' . (new \DateTime())->format('Y-m-d_H-i-s') . '.json';

        return $fileName;
    }

    public function exportProject(
        Project $project,
        bool $exportGeneralSettings,
        bool $exportDesignSettings,
        bool $exportSecuritySettings,
        bool $exportTranslations,
        bool $exportSubmissionRules,
        bool $exportFieldRules,
        bool $exportRulePackages
    ): array {
        if (!$exportGeneralSettings && !$exportDesignSettings && !$exportSecuritySettings && !$exportTranslations && !$exportSubmissionRules && !$exportFieldRules && !$exportRulePackages) {
            throw new ExportException('Select at least one element that you want to export.', ExportException::EMPTY_REQUEST);
        }

        // Change the active project for the database queries
        $activeProject = $this->projectHelper->getActiveProject();
        $this->projectHelper->setActiveProject($project);

        $data = [];

        if ($exportGeneralSettings) {
            $data['name'] = $project->getName();
            $data['description'] = $project->getDescription();
            $data['hosts'] = array_values($project->getHosts());
            $data['status'] = $project->getStatus();
            $data['spamScore'] = $project->getSpamScore();
            $data['statisticStorageLimit'] = $project->getStatisticStorageLimit();
            $data['languageSource'] = $project->getLanguageSource()->value;
            $data['silentModeEnabled'] = $project->isSilentModeEnabled();
            $data['spamDataReturned'] = $project->isSpamDataReturned();
            $data['metadataAllowed'] = $project->isMetadataAllowed();
            $data['metadataReturned'] = $project->isMetadataReturned();
            $data['apiDebugMode'] = $project->isApiDebugMode();
            $data['verificationSimulationMode'] = $project->isVerificationSimulationMode();
        }

        if ($exportDesignSettings) {
            $data['design'] = $this->exportDesignSettings($project);
        }

        if ($exportSecuritySettings) {
            $data['security'] = $this->exportSecuritySettings($project);
            $data['securityGuidelines'] = $this->exportSecurityGuidelines();
        }

        if ($exportTranslations) {
            $data['translations'] = $this->exportTranslations();
        }

        if ($exportSubmissionRules) {
            $data['submissionRules'] = $this->exportSubmissionRules();
        }

        if ($exportFieldRules) {
            $data['fieldRules'] = $this->exportFieldRules();
        }

        if ($exportRulePackages) {
            $data['rulePackages'] = $this->exportRulePackages();
        }

        // Change the active project back
        if ($activeProject) {
            $this->projectHelper->setActiveProject($activeProject);
        } else {
            $this->projectHelper->unsetActiveProject();
        }

        return [
            'specificationsVersion' => Specifications::SPECIFICATIONS_VERSION,
            'exportedAt' => (new \DateTime())->format(\DateTimeImmutable::RFC3339),
            'project' => $data,
        ];
    }

    protected function exportDesignSettings(Project $project): array
    {
        return $this->exportProjectSettings($project, [
            'designMode',
            'boxSize',
            'positionContainer',
            'displayContent',

            // Visible: Simple
            'colorWebsiteBackground',
            'colorWebsiteForeground',
            'colorWebsiteAccent',
            'colorHover',
            'colorSuccess',
            'colorFailure',

            // Visible: Advanced
            'boxRadius',
            'boxBorderWidth',
            'colorBackground',
            'colorBorder',
            'colorCheckbox',
            'colorText',
            'colorShadow',
            'colorShadowInset',
            'colorFocusCheckbox',
            'colorFocusCheckboxShadow',
            'colorLoadingCheckbox',
            'colorLoadingCheckboxAnimatedCircle',
            'colorSuccessBackground',
            'colorSuccessBorder',
            'colorSuccessCheckbox',
            'colorSuccessText',
            'colorSuccessShadow',
            'colorSuccessShadowInset',
            'colorFailureBackground',
            'colorFailureBorder',
            'colorFailureCheckbox',
            'colorFailureText',
            'colorFailureTextError',
            'colorFailureShadow',
            'colorFailureShadowInset',
            'showPingAnimation',
            'showMosparoLogo',

            // Invisible: Simple
            'fullPageOverlay',
            'colorLoaderBackground',
            'colorLoaderText',
            'colorLoaderCircle',
        ]);
    }

    protected function exportSecuritySettings(Project $project): array
    {
        return $this->exportProjectSettings($project, [
            'minimumTimeActive',
            'minimumTimeSeconds',

            'honeypotFieldActive',
            'honeypotFieldName',

            'delayActive',
            'delayNumberOfRequests',
            'delayDetectionTimeFrame',
            'delayTime',
            'delayMultiplicator',

            'lockoutActive',
            'lockoutNumberOfRequests',
            'lockoutDetectionTimeFrame',
            'lockoutTime',
            'lockoutMultiplicator',

            'proofOfWorkActive',
            'proofOfWorkComplexity',
            'proofOfWorkDynamicComplexityActive',
            'proofOfWorkDynamicComplexityMaxComplexity',
            'proofOfWorkDynamicComplexityNumberOfSubmissions',
            'proofOfWorkDynamicComplexityTimeFrame',
            'proofOfWorkDynamicComplexityBasedOnIpAddress',

            'equalSubmissionsActive',
            'equalSubmissionsNumberOfEqualSubmissions',
            'equalSubmissionsTimeFrame',
            'equalSubmissionsBasedOnIpAddress',

            'ipAllowList',
        ]);
    }

    protected function exportProjectSettings(Project $project, array $settingKeys): array
    {
        $settings = [];
        foreach ($project->getConfigValues() as $key => $value) {
            if (in_array($key, $settingKeys)) {
                $settings[] = [
                    'name' => $key,
                    'value' => $value,
                ];
            }
        }

        return $settings;
    }

    protected function exportSecurityGuidelines(): array
    {
        $securityGuidelines = [];
        $securityGuidelinesRepository = $this->entityManager->getRepository(SecurityGuideline::class);

        foreach ($securityGuidelinesRepository->findAll() as $securityGuideline) {
            $securityGuidelines[] = $securityGuideline->toArray();
        }

        return $securityGuidelines;
    }

    protected function exportTranslations(): array
    {
        $translations = [];
        $translationsRepository = $this->entityManager->getRepository(Translation::class);

        foreach ($translationsRepository->findAll() as $translation) {
            $translations[] = $translation->toArray();
        }

        return $translations;
    }

    protected function exportSubmissionRules(): array
    {
        $rules = [];
        $ruleRepository = $this->entityManager->getRepository(SubmissionRule::class);

        foreach ($ruleRepository->findAll() as $rule) {
            $rules[] = [
                'key' => $rule->getKey(),
                'enabled' => $rule->isEnabled(),
                'configValues' => $rule->getConfigValues(),
                'rating' => $rule->getRating() ?? 1,
            ];
        }

        return $rules;
    }

    protected function exportFieldRules(): array
    {
        $rules = [];
        $ruleRepository = $this->entityManager->getRepository(Rule::class);

        foreach ($ruleRepository->findAll() as $rule) {
            $items = [];
            foreach ($rule->getItems() as $item) {
                $items[] = [
                    'uuid' => $item->getUuid(),
                    'type' => $item->getType(),
                    'value' => $item->getValue(),
                    'rating' => $item->getSpamRatingFactor() ?? 1,
                ];
            }

            $rules[] = [
                'name' => $rule->getName(),
                'description' => $rule->getDescription(),
                'type' => $rule->getType(),
                'status' => (bool) $rule->getStatus(),
                'spamRatingFactor' => $rule->getSpamRatingFactor() ?? 1,
                'items' => $items,
                'uuid' => $rule->getUuid(),
            ];
        }

        return $rules;
    }

    protected function exportRulePackages(): array
    {
        $rulePackages = [];
        $rulePackageRepository = $this->entityManager->getRepository(RulePackage::class);

        foreach ($rulePackageRepository->findAll() as $rulePackage) {
            $rulePackages[] = [
                'uuid' => $rulePackage->getUuid(),
                'name' => $rulePackage->getName(),
                'type' => $rulePackage->getType()->value,
                'source' => $rulePackage->getSource(),
                'status' => (bool) $rulePackage->getStatus(),
                'spamRatingFactor' => $rulePackage->getSpamRatingFactor() ?? 1,
            ];
        }

        return $rulePackages;
    }
}