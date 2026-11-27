<?php

namespace Mosparo\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\Project;
use Mosparo\Entity\ProjectGroup;
use Mosparo\Entity\ProjectMember;
use Mosparo\Entity\User;
use Mosparo\Form\DesignSettingsFormType;
use Mosparo\Form\ProjectFormType;
use Mosparo\Helper\CleanupHelper;
use Mosparo\Helper\DesignHelper;
use Mosparo\Helper\LocaleHelper;
use Mosparo\Helper\ProjectHelper;
use Mosparo\Helper\RulePackageHelper;
use Mosparo\Twig\Tree\ProjectTreeNode;
use Mosparo\Util\TokenGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/project')]
class ProjectController extends AbstractController
{
    protected EntityManagerInterface $entityManager;

    protected ProjectHelper $projectHelper;

    protected DesignHelper $designHelper;

    protected CleanupHelper $cleanupHelper;

    protected TranslatorInterface $translator;

    protected LocaleHelper $localeHelper;

    public function __construct(EntityManagerInterface $entityManager,  ProjectHelper $projectHelper, DesignHelper $designHelper, CleanupHelper $cleanupHelper, TranslatorInterface $translator, LocaleHelper $localeHelper)
    {
        $this->entityManager = $entityManager;
        $this->projectHelper = $projectHelper;
        $this->designHelper = $designHelper;
        $this->cleanupHelper = $cleanupHelper;
        $this->translator = $translator;
        $this->localeHelper = $localeHelper;
    }

    #[Route('/', name: 'project_list_root')]
    #[Route('/group/{projectGroup}', name: 'project_list_group')]
    #[Route('/filter/{filter}', name: 'project_list_filtered_root')]
    #[Route('/group/{projectGroup}/filter/{filter}', name: 'project_list_filtered_group')]
    public function list(Request $request, $filter = '', ?ProjectGroup $projectGroup = null): Response
    {
        // Load the view from the user configuration
        $user = $this->getUser();
        $view = 'boxes';
        $statistic = 3;
        if ($user instanceof User) {
            $userView = $user->getConfigValue('projectListView');
            $userStatistic = $user->getConfigValue('projectListStatistic');

            if ($userView !== null) {
                $view = $userView;
            }

            if ($userStatistic !== null) {
                $statistic = $userStatistic;
            }
        }

        $statisticOptions = [-1, 1, 2, 3, 5, 7, 10, 14, 21, 30];
        if ($request->query->has('statistic') && $request->query->get('statistic')) {
            $queryStatistic = intval($request->query->get('statistic'));
            if (in_array($queryStatistic, $statisticOptions)) {
                $statistic = $queryStatistic;
            }

            if ($user instanceof User && $userStatistic !== $statistic) {
                $user->setConfigValue('projectListStatistic', $statistic);
                $this->entityManager->flush();
            }
        }

        $tree = clone $this->projectHelper->getByUserAccessibleProjectTree();
        $routeSuffix = 'root';

        // Find the subtree for the requested project group
        if ($projectGroup) {
            $tree = clone $this->projectHelper->getByUserAccessibleProjectTree();
            if ($tree->findChildForProjectGroup($projectGroup) === null) {
                throw $this->createNotFoundException();
            }

            $tree = $tree->findChildForProjectGroup($projectGroup) ?? new ProjectTreeNode($projectGroup);
            $routeSuffix = 'group';
        }

        // Determine the search query
        $searchQuery = '';
        if ($request->query->has('q') && trim($request->query->get('q'))) {
            $searchQuery = $request->query->get('q');

            $tree->findNodesForSearchTerm(mb_strtolower($searchQuery));
        }

        $activeProject = null;
        if ($this->projectHelper->hasActiveProject()) {
            $activeProject = $this->projectHelper->getActiveProject();
            $this->projectHelper->unsetActiveProject();
        }

        // Box view
        $numberOfSubmissionsByProject = null;

        if ($activeProject) {
            $this->projectHelper->setActiveProject($activeProject);
        }

        $baseQuery = [];
        $listQuery = [];
        if ($projectGroup) {
            $listQuery['projectGroup'] = $projectGroup->getId();
        }

        if ($searchQuery) {
            $baseQuery['q'] = $searchQuery;
            $listQuery['q'] = $searchQuery;
        }

        [ , $dateFormat, , ] = $this->localeHelper->determineLocaleValues($request);

        return $this->render('project/list.html.twig', [
            'treeNode' => $tree,
            'numberOfSubmissionsByProject' => $numberOfSubmissionsByProject,
            'view' => $view,
            'projectGroup' => $projectGroup,
            'filter' => $filter,
            'statistic' => $statistic,
            'statisticOptions' => $statisticOptions,
            'searchQuery' => $searchQuery,
            'baseQuery' => $baseQuery,
            'listQuery' => http_build_query($listQuery),
            'routeSuffix' => $routeSuffix,
            'dateFormat' => $dateFormat,
        ]);
    }

    #[Route('/switch-view/{view}', name: 'project_list_switch_view')]
    public function switchView($view): Response
    {
        $user = $this->getUser();

        $possibleViews = ['table', 'boxes'];
        if ($user instanceof User && in_array($view, $possibleViews)) {
            $user->setConfigValue('projectListView', $view);
            $this->entityManager->flush();
        }

        return $this->redirectToRoute('project_list_root');
    }

    #[Route('/create', name: 'project_create_root')]
    #[Route('/group/{projectGroup}/create', name: 'project_create_group')]
    public function create(Request $request, ?ProjectGroup $projectGroup = null): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CAN_CREATE_PROJECTS');

        $project = new Project();

        // Generate the public and private keys before validating the form.
        $tokenGenerator = new TokenGenerator();
        $project->setPublicKey($tokenGenerator->generateToken());
        $project->setPrivateKey($tokenGenerator->generateToken());

        if ($projectGroup) {
            $tree = clone $this->projectHelper->getByUserAccessibleProjectTree();
            if ($tree->findChildForProjectGroup($projectGroup) === null) {
                throw $this->createNotFoundException();
            }

            $project->setProjectGroup($projectGroup);
        }

        $tree = clone $this->projectHelper->getByUserAccessibleProjectTree();
        $tree->sort();

        $form = $this->createForm(ProjectFormType::class, $project, [
            'tree' => $tree
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $projectMember = new ProjectMember();
            $projectMember->setProject($project);
            $projectMember->setUser($this->getUser());
            $projectMember->setRole(ProjectMember::ROLE_OWNER);

            // Initial save
            $this->entityManager->persist($project);
            $this->entityManager->persist($projectMember);
            $this->entityManager->flush();

            // Set the active project
            $this->projectHelper->setActiveProject($project);

            // Prepare the css cache and save again
            $this->designHelper->generateCssCache($project);
            $this->entityManager->flush();

            return $this->redirectToRoute('project_create_wizard_design', ['_projectId' => $project->getId()]);
        }

        return $this->render('project/create.html.twig', [
            'form' => $form->createView(),
            'project' => $project,
        ]);
    }

    #[Route('/{_projectId}/create-wizard/design', name: 'project_create_wizard_design')]
    public function createWizardDesign(Request $request): Response
    {
        $project = $this->projectHelper->getActiveProject();
        $project->setConfigValue('designMode', 'simple');
        $config = $project->getConfigValues();

        $form = $this->createForm(DesignSettingsFormType::class, $config, ['mode' => 'simple']);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            foreach ($data as $key => $value) {
                if ($value === null) {
                    $value = '';
                }

                $project->setConfigValue($key, $value);
            }

            // Prepare the css cache
            $this->designHelper->generateCssCache($project);

            $this->entityManager->flush();

            return $this->redirectToRoute('project_create_wizard_security', ['_projectId' => $project->getId()]);
        }

        return $this->render('project/create-wizard/design.html.twig', [
            'form' => $form->createView(),
            'project' => $project,
            'sizeVariables' => $this->designHelper->getBoxSizeVariables(),
            'maxRadiusForLogo' => $this->designHelper->getMaxRadiusForLogo(),
            'mode' => 'simple',
        ]);
    }

    #[Route('/{_projectId}/create-wizard/security', name: 'project_create_wizard_security')]
    public function createWizardSecurity(Request $request): Response
    {
        $project = $this->projectHelper->getActiveProject();
        $config = $project->getConfigValues();
        $form = $this->createFormBuilder($config, ['translation_domain' => 'mosparo'])
            // Minimum time
            ->add('minimumTimeActive', CheckboxType::class, ['label' => 'settings.security.form.minimumTimeActive', 'required' => false])

            // Honeypot
            ->add('honeypotFieldActive', CheckboxType::class, ['label' => 'settings.security.form.honeypotFieldActive', 'required' => false])

            // Delay
            ->add('delayActive', CheckboxType::class, ['label' => 'settings.security.form.delayActive', 'required' => false])

            // Lockout
            ->add('lockoutActive', CheckboxType::class, ['label' => 'settings.security.form.lockoutActive', 'required' => false])

            // Proof of work
            ->add('proofOfWorkActive', CheckboxType::class, ['label' => 'settings.security.form.proofOfWorkActive', 'required' => false])

            // Equal submissions
            ->add('equalSubmissionsActive', CheckboxType::class, ['label' => 'settings.security.form.equalSubmissionsActive', 'required' => false])

            ->getForm();

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            foreach ($data as $key => $value) {
                $project->setConfigValue($key, $value);
            }

            $this->entityManager->flush();

            return $this->redirectToRoute('project_create_wizard_connection', ['_projectId' => $project->getId()]);
        }

        return $this->render('project/create-wizard/security.html.twig', [
            'form' => $form->createView(),
            'project' => $project,
        ]);
    }

    #[Route('/{_projectId}/create-wizard/connection', name: 'project_create_wizard_connection')]
    public function createWizardConnection(Request $request): Response
    {
        $project = $this->projectHelper->getActiveProject();
        return $this->render('project/create-wizard/connection.html.twig', [
            'project' => $project,
        ]);
    }

    #[Route('/{_projectId}/delete', name: 'project_delete')]
    public function delete(Request $request, RulePackageHelper $rulePackageHelper): Response
    {
        $project = $this->projectHelper->getActiveProject();

        if ($request->request->has('delete-token')) {
            $submittedToken = $request->request->get('delete-token');

            if ($this->isCsrfTokenValid('delete-project', $submittedToken)) {
                $projectGroup = $project->getProjectGroup();

                // Remove the cached resources
                $this->designHelper->clearCssCache($project);

                // Delete all to the project associated objects
                $this->cleanupHelper->cleanupProjectEntities($project);

                $this->entityManager->remove($project);
                $this->entityManager->flush();

                $session = $request->getSession();
                $session->getFlashBag()->add(
                    'success',
                    $this->translator->trans(
                        'project.delete.message.successfullyDeleted',
                        ['%projectName%' => $project->getName()],
                        'mosparo'
                    )
                );

                if ($projectGroup) {
                    return $this->redirectToRoute('project_list_group', ['projectGroup' => $projectGroup]);
                } else {
                    return $this->redirectToRoute('project_list_root');
                }
            }
        }

        return $this->render('project/delete.html.twig', [
            'project' => $project,
            'hasRulePackages' => $rulePackageHelper->hasRulePackages(),
        ]);
    }
}
