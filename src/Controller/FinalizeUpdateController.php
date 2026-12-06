<?php

namespace Mosparo\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Helper\ConfigHelper;
use Mosparo\Helper\DesignHelper;
use Mosparo\Helper\Migration\V14OptimizeRulesHelper;
use Mosparo\Helper\Migration\OptimizeRuleItemsAfterUpdateHelper;
use Mosparo\Helper\ProjectHelper;
use Mosparo\Kernel;
use Mosparo\Util\TokenGenerator;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/update')]
class FinalizeUpdateController extends AbstractController
{
    protected KernelInterface $kernel;

    protected ConfigHelper $configHelper;

    protected DesignHelper $designHelper;

    protected ProjectHelper $projectHelper;

    public function __construct(
        KernelInterface $kernel,
        ConfigHelper $configHelper,
        DesignHelper $designHelper,
        ProjectHelper $projectHelper
    ) {
        $this->kernel = $kernel;
        $this->configHelper = $configHelper;
        $this->designHelper = $designHelper;
        $this->projectHelper = $projectHelper;
    }

    #[Route('/finalize', name: 'update_finalize')]
    public function finalize(Request $request, Filesystem $filesystem, EntityManagerInterface $entityManager, LoggerInterface $logger): Response
    {
        $oldInstalledVersion = $this->configHelper->getEnvironmentConfigValue('mosparo_installed_version');
        if ($oldInstalledVersion === Kernel::VERSION) {
            return $this->redirectToRoute('dashboard');
        }

        // Prepare database and execute the migrations
        $application = new Application($this->kernel);
        $application->setAutoExit(false);

        $input = new ArrayInput(array(
            'command' => 'doctrine:migrations:migrate',
            '-n'
        ));

        $output = new BufferedOutput();
        $result = $application->run($input, $output);
        $migrationOutput = $output->fetch();

        // Close the connection to start with a clean state.
        $entityManager->getConnection()->close();

        if ($result !== Command::SUCCESS) {
            // If the migration failed, keep the old version in the config file so the finalization can be executed again.
            $logger->error(sprintf('Executing the migration failed. %s', $migrationOutput));

            return $this->render('finalize_update/finalize_failed.html.twig');
        }

        $tokenGenerator = new TokenGenerator();

        // Update the installed version
        $this->configHelper->writeEnvironmentConfig([
            'mosparo_installed_version' => Kernel::VERSION,
            'mosparo_assets_version' => $tokenGenerator->generateShortToken(),
            'mosparo_finalize_update' => true,
        ]);

        // Clear the cache after the upgrade
        $input = new ArrayInput(array(
            'command' => 'cache:clear',
            '-n'
        ));

        $output = new BufferedOutput();
        $application->run($input, $output);
        $output->fetch();

        // Refresh the frontend resources
        $this->designHelper->refreshFrontendResourcesForAllProjects();

        // Remove the temporary log file
        $session = $request->getSession();
        if ($session->has('temporaryLogFile')) {
            $filesystem->remove($session->get('temporaryLogFile'));
        }

        if ($session->has('upgradeMosparo')) {
            $session->remove('upgradeMosparo');
        }

        return $this->redirectToRoute('update_finalize_process', ['oldVersion' => $oldInstalledVersion]);
    }

    #[Route('/finalize/process', name: 'update_finalize_process')]
    public function finalizeProcess(Request $request, V14OptimizeRulesHelper $v14OptimizeRulesHelper, OptimizeRuleItemsAfterUpdateHelper $optimizeRuleItemsAfterUpdateHelper)
    {
        if (!$this->configHelper->getEnvironmentConfigValue('mosparo_finalize_update')) {
            return $this->redirectToRoute('dashboard');
        }

        $this->projectHelper->unsetActiveProject();

        // Process the rules for version 1.4
        if ($v14OptimizeRulesHelper->hasOpenTasks()) {
            return $this->redirectToRoute('update_finalize_process_v1_4', ['oldVersion' => $request->query->get('oldVersion')]);
        }

        // Optimize the rule items after the latest update, if the preparation version has changed
        if ($optimizeRuleItemsAfterUpdateHelper->hasOpenTasks()) {
            return $this->redirectToRoute('update_finalize_process_optimize_rule_items', ['oldVersion' => $request->query->get('oldVersion')]);
        }

        return $this->redirectToRoute('update_finalized', ['oldVersion' => $request->query->get('oldVersion')]);
    }

    #[Route('/finalize/process/v1.4', name: 'update_finalize_process_v1_4')]
    public function finalizeProcessV14(Request $request, V14OptimizeRulesHelper $v14OptimizeRulesHelper)
    {
        if (!$this->configHelper->getEnvironmentConfigValue('mosparo_finalize_update')) {
            return $this->redirectToRoute('dashboard');
        }

        $this->projectHelper->unsetActiveProject();

        if ($request->request->has('process') && $request->request->get('process')) {
            $submittedToken = $request->request->get('token');
            if (!$this->isCsrfTokenValid('process-tasks', $submittedToken)) {
                return new Response(null, 401);
            }

            $numberOfProcessedTasks = $v14OptimizeRulesHelper->processOpenTasks();

            if ($numberOfProcessedTasks === 0) {
                return new JsonResponse([
                    'finished' => true,
                ]);
            }

            return new JsonResponse([
                'processedTasks' => $numberOfProcessedTasks,
            ]);
        }

        return $this->render('finalize_update/process_v1_4.html.twig', [
            'numberOfTasks' => $v14OptimizeRulesHelper->countOpenTasks(),
            'urlAfterProcess' => $this->generateUrl('update_finalize_process', ['oldVersion' => $request->query->get('oldVersion')]),
        ]);
    }

    #[Route('/finalize/process/rule-items', name: 'update_finalize_process_optimize_rule_items')]
    public function finalizeProcessRuleItems(Request $request, OptimizeRuleItemsAfterUpdateHelper $optimizeRuleItemsAfterUpdateHelper)
    {
        if (!$this->configHelper->getEnvironmentConfigValue('mosparo_finalize_update')) {
            return $this->redirectToRoute('dashboard');
        }

        $this->projectHelper->unsetActiveProject();

        if ($request->request->has('process') && $request->request->get('process')) {
            $submittedToken = $request->request->get('token');
            if (!$this->isCsrfTokenValid('process-tasks', $submittedToken)) {
                return new Response(null, 401);
            }

            $numberOfProcessedTasks = $optimizeRuleItemsAfterUpdateHelper->processOpenTasks();

            if ($numberOfProcessedTasks === 0) {
                return new JsonResponse([
                    'finished' => true,
                ]);
            }

            return new JsonResponse([
                'processedTasks' => $numberOfProcessedTasks,
            ]);
        }

        return $this->render('finalize_update/process_rule_items.html.twig', [
            'numberOfTasks' => $optimizeRuleItemsAfterUpdateHelper->countOpenTasks(),
            'urlAfterProcess' => $this->generateUrl('update_finalize_process', ['oldVersion' => $request->query->get('oldVersion')]),
        ]);
    }

    #[Route('/finalized', name: 'update_finalized')]
    public function finalized(Request $request): Response
    {
        if (!$this->configHelper->getEnvironmentConfigValue('mosparo_finalize_update')) {
            return $this->redirectToRoute('dashboard');
        }

        $this->configHelper->writeEnvironmentConfig([
            'mosparo_finalize_update' => false,
        ]);

        $oldInstalledVersion = $request->query->get('oldVersion', '');
        $showGeoIp2Info = false;
        if ($this->configHelper->getEnvironmentConfigValue('geoipActive', false)) {
            $showGeoIp2Info = (
                version_compare($oldInstalledVersion, '1.2.2', '<') ||
                !$this->configHelper->getEnvironmentConfigValue('geoipAccountId', '')
            );
        }

        return $this->render('finalize_update/finalized.html.twig', [
            'showHostsAlert' => version_compare($oldInstalledVersion, '1.2.0', '<'),
            'showGeoIp2Info' => $showGeoIp2Info,
        ]);
    }
}
