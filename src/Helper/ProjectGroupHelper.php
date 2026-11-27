<?php

namespace Mosparo\Helper;

use Doctrine\ORM\EntityManagerInterface;
use Mosparo\Entity\ProjectGroup;
use Mosparo\Entity\User;
use Mosparo\Twig\Tree\ProjectTreeNode;
use Symfony\Bundle\SecurityBundle\Security;

class ProjectGroupHelper
{
    protected EntityManagerInterface $entityManager;

    protected Security $security;

    public function __construct(EntityManagerInterface $entityManager, Security $security)
    {
        $this->entityManager = $entityManager;
        $this->security = $security;
    }

    public function getProjectGroupTree(): array
    {
        $projectGroupRepository = $this->entityManager->getRepository(ProjectGroup::class);
        $rootGroups = $projectGroupRepository->findBy(['parent' => null], ['name' => 'ASC']);

        return $rootGroups;
    }

    public function getFullProjectGroupTreeForUser(): ProjectTreeNode
    {
        $root = new ProjectTreeNode(null);
        $tree = $this->getProjectGroupTree();

        foreach ($tree as $projectGroup) {
            $this->convertProjectGroupToTreeNode($projectGroup, $root);
        }

        return $root;
    }

    public function getProjectTreeForProjects(array $projects, ?ProjectTreeNode $root = null): ProjectTreeNode
    {
        $root ??= new ProjectTreeNode(null);

        foreach ($projects as $project) {
            if ($project->getProjectGroup() !== null) {
                $parent = $root->findChildForProjectGroup($project->getProjectGroup());

                if (!$parent) {
                    $parent = $this->createTreeNodeForProjectGroup($project->getProjectGroup(), $root);
                }

                $parent->addProject($project);
            } else {
                $root->addProject($project);
            }
        }

        return $root;
    }

    protected function convertProjectGroupToTreeNode(ProjectGroup $projectGroup, ProjectTreeNode $parent)
    {
        $node = new ProjectTreeNode($projectGroup);
        $parent->addChild($node);

        foreach ($projectGroup->getChildren() as $child) {
            $this->convertProjectGroupToTreeNode($child, $node);
        }

        // Set the empty flag of the node so users without projects can see if it is empty or not.
        $node->setEmpty($projectGroup->getProjects()->isEmpty());

        $user = $this->security->getUser();
        if (!($user instanceof User)) {
            return;
        }

        foreach ($projectGroup->getProjects() as $project) {
            if ($this->security->isGranted('ROLE_ADMIN') || $project->isProjectMember($user)) {
                $node->addProject($project);
            }
        }
    }

    protected function createTreeNodeForProjectGroup(?ProjectGroup $projectGroup, ProjectTreeNode $root): ProjectTreeNode
    {
        $node = new ProjectTreeNode($projectGroup);

        if ($projectGroup->getParent() === null) {
            $parent = $root;
        } else {
            $parent = $root->findChildForProjectGroup($projectGroup->getParent());
            if (!$parent) {
                $parent = $this->createTreeNodeForProjectGroup($projectGroup->getParent(), $root);
            }
        }

        $parent->addChild($node);

        return $node;
    }
}
