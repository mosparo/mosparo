<?php

namespace Mosparo\Controller\ProjectRelated;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Kir\StringUtils\Matching\Wildcards\Pattern;
use Mosparo\Entity\Rule;
use Mosparo\Entity\RuleItem;
use Mosparo\Form\RuleFormType;
use Mosparo\Form\RuleItemFormType;
use Mosparo\Helper\InterfaceHelper;
use Mosparo\Helper\RuleTesterHelper;
use Mosparo\Rules\FieldRule\RuleTypeManager;
use Mosparo\Rules\FieldRule\Type\RuleTypeInterface;
use Mosparo\Rules\FieldRule\Type\UnicodeBlockRuleType;
use Mosparo\UserInterface\GridTable\Adapter\OrmAdapter;
use Mosparo\UserInterface\GridTable\Column;
use Mosparo\UserInterface\GridTable\Factory;
use Mosparo\Util\EnvironmentUtil;
use Mosparo\Util\HashUtil;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/project/{_projectId}/rules/field-rules')]
class FieldRuleController extends AbstractController implements ProjectRelatedInterface
{
    use ProjectRelatedTrait;

    protected EntityManagerInterface $entityManager;

    protected TranslatorInterface $translator;

    protected RuleTypeManager $ruleTypeManager;

    public function __construct(EntityManagerInterface $entityManager, TranslatorInterface $translator, RuleTypeManager $ruleTypeManager)
    {
        $this->entityManager = $entityManager;
        $this->translator = $translator;
        $this->ruleTypeManager = $ruleTypeManager;
    }

    #[Route('/', name: 'rules_field_rule_list')]
    #[Route('/filter/{filter}', name: 'rules_field_rule_list_filtered')]
    public function index(Factory $factory, $filter = ''): Response
    {
        $filteredType = null;
        if (in_array($filter, $this->ruleTypeManager->getRuleTypeKeys())) {
            $filteredType = $filter;
        }

        $adapter = (new OrmAdapter($this->entityManager, Rule::class))
            ->setQueryCallback(function (QueryBuilder $qb) use ($filteredType) {
                if ($filteredType !== null) {
                    $qb
                        ->andWhere('e.type = :filteredType')
                        ->setParameter('filteredType', $filteredType)
                    ;
                }
            })
        ;

        $table = $factory->create($adapter)
            ->addColumn(new Column('name', 'rules.fieldRule.list.name'))
            ->addColumn(new Column(
                'type',
                'rules.fieldRule.list.type',
                template: 'project_related/rules/field_rule/list/_rule_type.html.twig',
            ))
            ->addColumn(new Column(
                'status',
                'rules.fieldRule.list.status',
                template: 'project_related/rules/field_rule/list/_status.html.twig',
            ))
            ->addColumn(new Column(
                'actions',
                'rules.fieldRule.list.actions',
                sortable: false,
                mapped: false,
                template: 'project_related/rules/field_rule/list/_actions.html.twig',
                cellClass: 'collapsed-label-invisible action-buttons',
            ))
            ->setSortBy('name')
        ;

        $table->query();

        // Count the rule types
        $qb = $this->entityManager->createQueryBuilder();
        $qb
            ->select('r.type, COUNT(r) AS countRules')
            ->from(Rule::class, 'r')
            ->groupBy('r.type');
        $numberOfRulesByType = [];
        foreach ($qb->getQuery()->getArrayResult() as $result) {
            $numberOfRulesByType[$result['type']] = $result['countRules'];
        }

        return $this->render('project_related/rules/field_rule/list.html.twig', [
            'table' => $table,
            'ruleTypes' => $this->ruleTypeManager->getRuleTypes(),
            'numberOfRulesByType' => $numberOfRulesByType,
            'filter' => $filter
        ]);
    }

    #[Route('/create/choose-type', name: 'rules_field_rule_create_choose_type')]
    public function createChooseType(RuleTypeManager $ruleTypeManager): Response
    {
        return $this->render('project_related/rules/field_rule/create_choose_type.html.twig', [
            'ruleTypes' => $ruleTypeManager->getRuleTypes()
        ]);
    }

    #[Route('/create/{type}', name: 'rules_field_rule_create_with_type')]
    public function createWithType(Request $request, $type, EntityManagerInterface $entityManager): Response
    {
        $ruleType = $this->ruleTypeManager->getRuleType($type);

        $rule = new Rule();
        $rule->setType($type);

        $form = $this->createFormBuilder($rule, ['translation_domain' => 'mosparo'])
            ->add('name', TextType::class, ['label' => 'rules.fieldRule.form.rule.name'])
            ->getForm();

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($rule);
            $entityManager->flush();

            return $this->redirectToRoute('rules_field_rule_edit', ['_projectId' => $this->getActiveProject()->getId(), 'id' => $rule->getId()]);
        }

        return $this->render('project_related/rules/field_rule/create_with_type.html.twig', [
            'rule' => $rule,
            'form' => $form->createView(),
            'ruleType' => $ruleType
        ]);
    }

    #[Route('/{id}/edit', name: 'rules_field_rule_edit')]
    public function edit(Request $request, Rule $rule, EntityManagerInterface $entityManager, InterfaceHelper $interfaceHelper): Response
    {
        $readOnly = false;
        if (!$this->projectHelper->canManage()) {
            $readOnly = true;
        }

        $ruleType = $this->ruleTypeManager->getRuleType($rule->getType());

        $form = $this->createForm(RuleFormType::class, $rule, [ 'rule_type' => $ruleType, 'readonly' => $readOnly, 'locale' => $request->getLocale() ]);
        $form->handleRequest($request);

        if (!$readOnly && $form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $session = $request->getSession();
            $session->getFlashBag()->add(
                'success',
                $this->translator->trans(
                    'rules.fieldRule.edit.message.successfullySaved',
                    [],
                    'mosparo'
                )
            );

            return $this->redirectToRoute('rules_field_rule_list', ['_projectId' => $this->getActiveProject()->getId()]);
        }

        $valueOptions = $this->getValueOptions($request, $ruleType);

        return $this->render('project_related/rules/field_rule/edit.html.twig', [
            'rule' => $rule,
            'typeOptions' => $this->buildFrontendChoices($ruleType->getSubtypes()),
            'valueOptions' => $valueOptions,
            'validatorPattern' => $ruleType->getValidatorPattern(),
            'form' => $form->createView(),
            'ruleType' => $ruleType,
            'baseChunkSize' => $this->determineBaseChunkSize(),
            'tabulatorPageSizeOptions' => array_values($interfaceHelper->getNumberOfItemsPerPageOptions()),
            'tabulatorPageSize' => $interfaceHelper->determineNumberOfItemsPerPage($request),
        ]);
    }

    #[Route('/{id}/load-items', name: 'rules_field_rule_load_items')]
    public function loadItems(Request $request, Rule $rule, EntityManagerInterface $entityManager): Response
    {
        $submittedToken = $request->query->get('token');
        if (!$this->isCsrfTokenValid('manage-rule', $submittedToken)) {
            return new Response(null, 401);
        }

        $page = max(1, (int) $request->query->get('page', 1));
        $itemsPerPage = max(1, (int) $request->query->get('size', 10));

        $data = [];
        $ruleType = $this->ruleTypeManager->getRuleType($rule->getType());

        $qb = $entityManager->createQueryBuilder();
        $qb
            ->from('Mosparo\Entity\RuleItem', 'ri')
            ->andWhere('ri.rule = :rule')
            ->setParameter('rule', $rule);

        $queryData = $request->query->all();
        $activeFilters = $queryData['activeFilters'] ?? [];

        if (is_array($activeFilters) && $activeFilters) {
            if (isset($activeFilters['type'])) {
                $qb
                    ->andWhere('ri.type = :type')
                    ->setParameter('type', $activeFilters['type']);
            }

            if (isset($activeFilters['value'])) {
                $valueOptions = $this->getValueOptions($request, $ruleType);

                if ($valueOptions) {
                    $matchingValues = $this->findMatchingValues($valueOptions, $activeFilters['value']);
                    $qb
                        ->andWhere('ri.value IN (:values)')
                        ->setParameter('values', $matchingValues, ArrayParameterType::STRING);
                } else {
                    $qb
                        ->andWhere('ri.value LIKE :value')
                        ->setParameter('value', str_replace('*', '%', $activeFilters['value']));
                }
            }

            if (isset($activeFilters['srfMin'])) {
                $qb
                    ->andWhere('ri.spamRatingFactor > :srfMin')
                    ->setParameter('srfMin', intval($activeFilters['srfMin']));
            }

            if (isset($activeFilters['srfMax'])) {
                $qb
                    ->andWhere('ri.spamRatingFactor < :srfMax')
                    ->setParameter('srfMax', intval($activeFilters['srfMax']));
            }
        }

        $countQb = clone $qb;
        $countQb->select('COUNT(ri.id) as count');
        $numberOfItems = $countQb->getQuery()->getSingleScalarResult();

        $qb
            ->select('ri')
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage);

        $sort = $queryData['sort'] ?? [];
        if (is_array($sort) && $sort) {
            $sort = current($sort);

            $allowedFields = ['type', 'value', 'spamRatingFactor'];
            $allowedDirections = ['asc', 'desc'];

            if (in_array($sort['field'], $allowedFields) && in_array($sort['dir'], $allowedDirections)) {
                $qb->orderBy('ri.' . $sort['field'], $sort['dir']);
            }
        }

        foreach ($qb->getQuery()->toIterable() as $item) {
            $data[] = [
                'id' => $item->getId(),
                'uuid' => $item->getUuid(),
                'type' => $item->getType(),
                'value' => $item->getValue(),
                'spamRatingFactor' => $item->getSpamRatingFactor(),
            ];

            $entityManager->detach($item);
        }

        return new JsonResponse([
            'data' => $data,
            'last_page' => ceil($numberOfItems / $itemsPerPage),
        ]);
    }

    #[Route('/{id}/save-changes', name: 'rules_field_rule_edit_save_changes')]
    public function saveChanges(Request $request, Rule $rule, EntityManagerInterface $entityManager): Response
    {
        $submittedToken = $request->request->get('token');
        if (!$this->isCsrfTokenValid('save-changes', $submittedToken)) {
            return new Response(null, 401);
        }

        $changes = $request->request->all()['changes'] ?? null;
        if (!$changes) {
            return new Response(null, 400);
        }

        $ruleItemRepository = $entityManager->getRepository(RuleItem::class);
        $ruleType = $this->ruleTypeManager->getRuleType($rule->getType());
        $processed = [];
        $newItems = [];
        $rejected = [];
        foreach ($changes as $change) {
            $type = $change['type'] ?? null;
            if (!$type) {
                continue;
            }

            if ($type === 'field') {
                $fieldName = $change['data']['name'] ?? null;
                $value = $change['data']['value'] ?? null;

                if (!is_string($fieldName)) {
                    continue;
                }

                if (
                    ($fieldName === 'name' && (!is_string($value) || trim($value) === '')) ||
                    ($fieldName === 'description' && !is_string($value)) ||
                    (in_array($fieldName, ['status', 'spamRatingFactor']) && !is_numeric($value))
                ) {
                    $rejected[] = [
                        'type' => 'field',
                        'fieldName' => $fieldName,
                    ];
                    continue;
                }

                if ($fieldName === 'name') {
                    $rule->setName($value);
                } else if ($fieldName === 'description') {
                    $rule->setDescription($value);
                } else if ($fieldName === 'status') {
                    $rule->setStatus(($value) ? 1 : 0);
                } else if ($fieldName === 'spamRatingFactor') {
                    $rule->setSpamRatingFactor(min(max(0.1, floatval($value ?? 1)), 1000000));
                }

                $processed[] = [
                    'type' => 'field',
                    'fieldName' => $fieldName,
                ];
            } else if ($type === 'item') {
                $id = $change['data']['id'] ?? null;
                $uuid = $change['data']['uuid'] ?? null;
                $itemType = $change['data']['type'] ?? null;
                $itemValue = $change['data']['value'] ?? null;
                if (($id && !is_numeric($id)) || !is_string($uuid) || !is_string($itemType) || !is_string($itemValue) || !$ruleType->isValidValue($itemType, $itemValue)) {
                    $rejected[] = [
                        'type' => 'item',
                        'uuid' => $uuid,
                    ];
                    continue;
                }

                $possibleItems = $ruleItemRepository->findBy([
                    'rule' => $rule,
                    'type' => $itemType,
                    'hashedValue' => HashUtil::prepareRuleValueHash($itemType, $itemValue),
                ]);

                $item = null;
                foreach ($possibleItems as $possibleItem) {
                    if ($possibleItem->getUuid() === $uuid) {
                        $item = $possibleItem;
                        break;
                    }
                }
                if ($possibleItems && !$item) {
                    $rejected[] = [
                        'type' => 'item',
                        'uuid' => $uuid,
                        'reason' => 'duplicate',
                    ];
                    continue;
                }

                if (!$id) {
                    if (!$item) {
                        $item = $ruleItemRepository->findOneBy([
                            'rule' => $rule,
                            'uuid' => $uuid,
                        ]);
                    }

                    if (!$item) {
                        $item = (new RuleItem())
                            ->setRule($rule)
                            ->setUuid($uuid);

                        $newItems[] = $item;
                        $entityManager->persist($item);
                    }
                } else {
                    $item = $ruleItemRepository->findOneBy([
                        'id' => $id,
                        'rule' => $rule,
                    ]);

                    if (!$item) {
                        $rejected[] = [
                            'type' => 'item',
                            'uuid' => $uuid,
                        ];
                        continue;
                    }
                }

                $rating = min(max(-1000000, floatval($change['data']['spamRatingFactor'] ?? 1)), 1000000);
                $item
                    ->setType($change['data']['type'])
                    ->setValue($change['data']['value'])
                    ->setSpamRatingFactor($rating);

                $processed[] = [
                    'type' => 'item',
                    'uuid' => $item->getUuid(),
                ];
            }

            $entityManager->flush();
        }

        // Add the IDs of the newly saved items to add them to the row in the frontend.
        foreach ($newItems as $newItem) {
            foreach ($processed as $key => $processedData) {
                if (($processedData['uuid'] ?? null) === $newItem->getUuid()) {
                    $processed[$key]['id'] = $newItem->getId();
                }
            }
        }

        return new JsonResponse([
            'success' => true,
            'processed' => $processed,
            'rejected' => $rejected,
        ]);
    }

    #[Route('/{id}/add-multiple', name: 'rules_field_rule_edit_add_multiple')]
    public function addMultiple(Request $request, Rule $rule, EntityManagerInterface $entityManager): Response
    {
        $submittedToken = $request->request->get('token');
        if (!$this->isCsrfTokenValid('add-multiple-items', $submittedToken)) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'CSRF token invalid'], 401);
        }

        $items = $request->request->get('items');
        if (!$items) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Items missing'], 400);
        }

        $ruleType = $this->ruleTypeManager->getRuleType($rule->getType());
        $allowedTypes = array_map(function ($type) { return $type['key']; }, $ruleType->getSubtypes());

        $items = json_decode($request->request->get('items'), true);
        if (!is_array($items)) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Data invalid'], 400);
        }

        $counters = ['added' => 0, 'skipped' => 0, 'invalid' => 0];
        $types = [];
        $values = [];
        $hashedValues = [];
        foreach ($items as $key => $item) {
            if (!is_array($item) || !is_string($item[0] ?? null) || !is_string($item[1] ?? null)) {
                unset($items[$key]);
                $counters['invalid']++;
                continue;
            }

            $type = $item[0];
            if (!in_array($type, $allowedTypes)) {
                continue;
            }

            if (!in_array($type, $types)) {
                $types[] = $type;
            }

            $values[] = $item[1];
            $hashedValues[] = HashUtil::prepareRuleValueHash($type, $item[1]);
        }

        if (!$types || !$values) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'No types or no values found'], 400);
        }

        $sameType = (count($types) === 1);

        $qb = $entityManager->createQueryBuilder();
        $qb
            ->from('Mosparo\Entity\RuleItem', 'ri')
            ->andWhere('ri.rule = :rule')
            ->andWhere('ri.hashedValue IN (:hashedValues)')
            ->setParameter('rule', $rule)
            ->setParameter('hashedValues', $hashedValues, ArrayParameterType::STRING)
        ;

        if (!$sameType) {
            $qb
                ->select('ri.type, ri.hashedValue');

            $existingItems = $qb->getQuery()->getArrayResult();
        } else {
            $qb
                ->select('ri.hashedValue')
                ->andWhere('ri.type = :type')
                ->setParameter('type', current($types));

            $existingItems = $qb->getQuery()->getSingleColumnResult();
        }

        foreach ($items as $itemData) {
            $type = $itemData[0];
            if (!in_array($type, $allowedTypes)) {
                $counters['invalid']++;
                continue;
            }

            $hashedValue = HashUtil::prepareRuleValueHash($type, $itemData[1]);

            if ($existingItems) {
                if (!$sameType) {
                    $found = false;
                    foreach ($existingItems as $exItem) {
                        if ($exItem['hashedValue'] === null) {
                            continue;
                        }

                        if ($exItem['type'] === $type && $exItem['hashedValue'] === $hashedValue) {
                            $found = true;
                            break;
                        }
                    }

                    if ($found) {
                        $counters['skipped']++;
                        continue;
                    }
                } else {
                    if (in_array($hashedValue, $existingItems)) {
                        $counters['skipped']++;
                        continue;
                    }
                }
            }

            $value = $itemData[1];
            if (!$ruleType->isValidValue($type, $value)) {
                $counters['invalid']++;
                continue;
            }

            $rating = min(max(-1000000, floatval($itemData[2] ?? 1)), 1000000);
            $item = new RuleItem();
            $item
                ->setRule($rule)
                ->setType($type)
                ->setValue($value)
                ->setSpamRatingFactor($rating);

            // Add the new item to the existing ones so if we have a value multiple times, it will get skipped next time.
            if (!$sameType) {
                $existingItems[] = ['type' => $type, 'hashedValue' => $hashedValue];
            } else {
                $existingItems[] = $hashedValue;
            }

            $entityManager->persist($item);
            $counters['added']++;
        }

        $entityManager->flush();

        $chunkSizeData = [];
        $adjustChunkSize = $this->determineChunkSizeAdjustment();
        if ($adjustChunkSize && $counters['skipped'] === 0) {
            $chunkSizeData['chunkSize'] = $adjustChunkSize;
        }

        return new JsonResponse([
            'success' => true,
            'counters' => $counters,
        ] + $chunkSizeData);
    }

    #[Route('/{id}/delete-selected', name: 'rules_field_rule_edit_delete_selected')]
    public function deleteSelected(Request $request, Rule $rule, EntityManagerInterface $entityManager): Response
    {
        $submittedToken = $request->request->get('token');
        if (!$this->isCsrfTokenValid('delete-selected-items', $submittedToken)) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'CSRF token invalid'], 401);
        }

        $requestData = $request->request->all();
        $itemIds = $requestData['deleteItemIds'] ?? null;

        if ($itemIds === null) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Item IDs missing'], 400);
        }

        $qb = $entityManager->createQueryBuilder();
        $qb
            ->select('ri')
            ->from('Mosparo\Entity\RuleItem', 'ri')
            ->where('ri.rule = :rule')
            ->andWhere('ri.id IN (:ids)')
            ->setParameter('rule', $rule)
            ->setParameter('ids', $itemIds, ArrayParameterType::INTEGER);

        try {
            foreach ($qb->getQuery()->getResult() as $item) {
                $entityManager->remove($item);
            }

            $entityManager->flush();
        } catch (\Exception $e) {
            return new JsonResponse([
                'success' => false,
                'errorMessage' => $e->getMessage(),
            ]);
        }

        return new JsonResponse([
            'success' => true,
        ]);
    }

    #[Route('/{id}/delete', name: 'rules_field_rule_delete')]
    public function delete(Request $request, Rule $rule, EntityManagerInterface $entityManager): Response
    {
        if ($request->request->has('delete-token')) {
            $submittedToken = $request->request->get('delete-token');

            if ($this->isCsrfTokenValid('delete-rule', $submittedToken)) {
                // Using the query for maximum performance. Especially important for rules with thousands
                // of rule items.
                $qb = $entityManager->createQueryBuilder();
                $qb
                    ->delete('Mosparo\Entity\RuleItem', 'ri')
                    ->andWhere('ri.rule = :rule')
                    ->setParameter('rule', $rule)
                    ->getQuery()
                    ->execute();

                $entityManager->remove($rule);
                $entityManager->flush();

                $session = $request->getSession();
                $session->getFlashBag()->add(
                    'success',
                    $this->translator->trans(
                        'rules.fieldRule.delete.message.successfullyDeleted',
                        ['%ruleName%' => $rule->getName()],
                        'mosparo'
                    )
                );

                return $this->redirectToRoute('rules_field_rule_list', ['_projectId' => $this->getActiveProject()->getId()]);
            }
        }

        return $this->render('project_related/rules/field_rule/delete.html.twig', [
            'rule' => $rule,
        ]);
    }

    #[Route('/{id}/export-items', name: 'rules_field_rule_export_items')]
    public function exportItems(Request $request, Rule $rule, EntityManagerInterface $entityManager): Response
    {
        $qb = $entityManager->createQueryBuilder();
        $qb
            ->from('Mosparo\Entity\RuleItem', 'ri')
            ->andWhere('ri.rule = :rule')
            ->setParameter('rule', $rule);

        $qbCount = (clone $qb)
            ->select('COUNT(ri.id)')
        ;
        $numberOfItemsPerIteration = 1000;
        $numberOfItems = $qbCount->getQuery()->getSingleScalarResult();
        $numberOfIterations = ceil($numberOfItems / $numberOfItemsPerIteration);

        $qb
            ->select('ri')
            ->setMaxResults($numberOfItemsPerIteration)
        ;

        $response = new StreamedResponse();
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->setCallback(function () use ($entityManager, $qb, $numberOfIterations, $numberOfItemsPerIteration): void {
            $handle = fopen("php://output", 'w');
            fputcsv($handle, ['Type', 'Value', 'Rating'], ',', '"', '\\');

            for ($idx = 0; $idx < $numberOfIterations; $idx++) {
                $qbi = clone $qb;
                $qbi
                    ->setFirstResult($idx * $numberOfItemsPerIteration)
                ;

                foreach ($qbi->getQuery()->getResult() as $ruleItem) {
                    fputcsv($handle, [$ruleItem->getType(), $ruleItem->getValue(), $ruleItem->getSpamRatingFactor()], ',', '"', '\\');

                    $entityManager->detach($ruleItem);
                }

                flush();
            }

            fclose($handle);

            flush();
        });

        return $response;
    }

    #[Route('/add-value-to-rule/get-options', name: 'rules_field_rule_add_value_get_options')]
    public function addValueGetOptions(Request $request, RuleTypeManager $ruleTypeManager, RuleTesterHelper $ruleTesterHelper): Response
    {
        $value = $request->query->get('value');
        $fieldPath = $request->query->get('fieldPath');

        if (!$value || !$fieldPath) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Required parameters missing.']);
        }

        $name = $this->getFieldName($fieldPath);

        $possibleRuleTypes = [];
        $possibleRuleTypeKeys = [];
        foreach ($ruleTypeManager->getRuleTypes() as $ruleType) {
            if ($ruleTesterHelper->isRuleTypeApplicable($ruleType, $fieldPath)) {
                $possibleRuleTypes[] = $ruleType;
                $possibleRuleTypeKeys[] = $ruleType->getKey();
            }
        }

        $possibleFieldRules = [];
        $qb = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(Rule::class, 'r')
            ->where('r.project = :project')
            ->andWhere('r.type IN (:possibleRuleTypes)')
            ->setParameter('project', $this->getActiveProject())
            ->setParameter('possibleRuleTypes', $possibleRuleTypeKeys, ArrayParameterType::STRING)
            ->orderBy('r.name')
        ;

        foreach ($qb->getQuery()->getResult() as $rule) {
            $possibleFieldRules[$rule->getName()] = $rule;
        }

        return new JsonResponse([
            'content' => $this->renderView('project_related/rules/field_rule/add_value_to_rule/get_options.html.twig', [
                'name' => $name,
                'value' => $value,
                'possibleRuleTypes' => $possibleRuleTypes,
                'possibleFieldRules' => $possibleFieldRules,
            ]),
        ]);
    }

    #[Route('/add-value-to-rule/form', name: 'rules_field_rule_add_value_form')]
    public function addValueForm(Request $request, RuleTypeManager $ruleTypeManager): Response
    {
        $value = $request->query->get('value');
        $fieldPath = $request->query->get('fieldPath');
        $action = $request->query->get('action');
        $ruleId = $request->query->get('rule');
        $ruleTypeKey = $request->query->get('ruleType');

        if (!$value || !$fieldPath || !$action || (!$ruleId && !$ruleTypeKey)) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Required parameters missing.']);
        }

        $name = $this->getFieldName($fieldPath);

        $rule = null;
        if ($action === 'choose-rule') {
            $ruleRepository = $this->entityManager->getRepository(Rule::class);
            $rule = $ruleRepository->find($ruleId);
            $ruleTypeKey = $rule->getType();
        }

        $ruleType = $ruleTypeManager->getRuleType($ruleTypeKey);

        if (!$rule && !$ruleType) {
            return new JsonResponse(['error' => true, 'errorMessage' => 'Invalid action or the selected object was not found.']);
        }

        if ($rule === null) {
            $rule = (new Rule())->setType($ruleType->getKey());;
        }

        $ruleItem = $ruleType->convertValueIntoRuleItem($value)
            ->setRule($rule);

        $data = [
            'rule' => $rule,
            'ruleItem' => $ruleItem,
        ];
        $formBuilder = $this->createFormBuilder($data, ['translation_domain' => 'mosparo']);

        if ($action === 'add-rule') {
            $formBuilder->add('rule', RuleFormType::class, ['rule_type' => $ruleType]);
        }

        $formBuilder->add('ruleItem', RuleItemFormType::class, [
            'rule_type' => $ruleType,
            'locale' => $request->getLocale(),
            'block_duplicated_value' => ($action !== 'add-rule'),
        ]);
        $form = $formBuilder->getForm();

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($action === 'add-rule') {
                $rule = $data['rule'];
                $this->entityManager->persist($rule);
            }

            $ruleItem = $data['ruleItem'];
            $ruleItem->setRule($rule);

            $this->entityManager->persist($ruleItem);
            $this->entityManager->flush();

            return new JsonResponse([
                'success' => true,
                'content' => $this->renderView('project_related/rules/field_rule/add_value_to_rule/success.html.twig', [
                    'action' => $action,
                    'name' => $name,
                    'value' => $value,
                    'rule' => $rule,
                ]),
            ]);
        }

        return new JsonResponse([
            'content' => $this->renderView('project_related/rules/field_rule/add_value_to_rule/get_form.html.twig', [
                'action' => $action,
                'name' => $name,
                'value' => $value,
                'form' => $form->createView(),
                'rule' => $rule,
            ]),
            'url' => $this->generateUrl(
                'rules_field_rule_add_value_form',
                array_merge(
                    ['_projectId' => $this->getActiveProject()->getId()],
                    $request->query->all(),
                )
            ),
        ]);
    }

    public function buildFrontendChoices(array $subtypes): array
    {
        $choices = [];
        foreach ($subtypes as $subtype) {
            $choices[$subtype['key']] = $this->translator->trans($subtype['name'], [], 'mosparo');
        }

        return $choices;
    }

    protected function getValueOptions(Request $request, RuleTypeInterface $ruleType)
    {
        $valueOptions = [];

        if ($ruleType instanceof UnicodeBlockRuleType) {
            $valueOptions = $ruleType->getValueOptions($request->getLocale());
        }

        return $valueOptions;
    }

    public function findMatchingValues(array $options, $pattern)
    {
        $matchingOptions = [];
        $pattern = Pattern::create(mb_strtolower($pattern));
        foreach ($options as $key => $label) {
            if ($pattern->match(mb_strtolower($label))) {
                $matchingOptions[] = $key;
            }
        }

        return $matchingOptions;
    }

    protected function determineBaseChunkSize(): int
    {
        $memoryLimit = EnvironmentUtil::getMemoryLimitInBytes();
        $chunkSizesKilo = [
            0 => 4,
            64 => 16,
            128 => 32,
            256 => 64,
        ];

        $baseChunkSize = 4; // Use 4 KiB if the memory limit is 0
        foreach ($chunkSizesKilo as $memInM => $chunkInKilo) {
            $memInBytes = $memInM * 1024 * 1024;
            if ($memInBytes < $memoryLimit) {
                $baseChunkSize = $chunkInKilo;
            }
        }

        return $baseChunkSize * 1024;
    }

    protected function determineChunkSizeAdjustment(): ?string
    {
        $peakMemory = memory_get_peak_usage();
        $memoryLimit = EnvironmentUtil::getMemoryLimitInBytes();

        if ($peakMemory > $memoryLimit * 0.8) {
            return 'decrease';
        } else if ($peakMemory < $memoryLimit * 0.25) {
            return 'increase';
        }

        return null;
    }

    protected function getFieldName(string $fieldPath): string
    {
        if (substr($fieldPath, 0, strpos($fieldPath, '.')) === 'client') {
            $strings = [
                'client.ipAddress' =>'submission.view.data.client.ipAddress',
                'client.userAgent' =>'submission.view.data.client.userAgent',
                'client.asNumber' => 'submission.view.data.client.asNumber',
                'client.asOrganization' => 'submission.view.data.client.asOrganization',
                'client.country' => 'submission.view.data.client.country',
            ];

            return $this->translator->trans($strings[$fieldPath] ?? $fieldPath, [], 'mosparo');
        } else {
            return substr($fieldPath, strrpos($fieldPath, '.') + 1);
        }
    }
}
