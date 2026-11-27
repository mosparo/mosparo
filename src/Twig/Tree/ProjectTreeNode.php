<?php

namespace Mosparo\Twig\Tree;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Mosparo\Entity\Project;
use Mosparo\Entity\ProjectGroup;

class ProjectTreeNode
{
    protected ?ProjectGroup $projectGroup;

    protected Collection $children;

    protected Collection $projects;

    protected bool $empty = true;

    public function __construct(?ProjectGroup $projectGroup = null)
    {
        $this->projectGroup = $projectGroup;
        $this->children = new ArrayCollection();
        $this->projects = new ArrayCollection();
    }

    public function getProjectGroup(): ProjectGroup
    {
        return $this->projectGroup;
    }

    public function addChild(ProjectTreeNode $child): self
    {
        $this->children->add($child);

        return $this;
    }

    public function hasChildren(): bool
    {
        return !$this->children->isEmpty();
    }

    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function findChildForProjectGroup(ProjectGroup $projectGroup): ?self
    {
        if ($this->projectGroup?->getId() === $projectGroup->getId()) {
            return $this;
        }

        if ($this->hasChildren()) {
            foreach ($this->children as $child) {
                $res = $child->findChildForProjectGroup($projectGroup);

                if ($res) {
                    return $res;
                }
            }
        }

        return null;
    }

    public function findNodesForSearchTerm(string $searchTerm): bool
    {
        foreach ($this->children as $child) {
            if (!$child->findNodesForSearchTerm($searchTerm) && !str_contains(mb_strtolower($child->getProjectGroup()->getName()), $searchTerm)) {
                $this->children->removeElement($child);
            }
        }

        foreach ($this->projects as $project) {
            if (!str_contains(mb_strtolower($project->getName()), $searchTerm)) {
                $this->projects->removeElement($project);
            }
        }

        return (!$this->children->isEmpty() || !$this->projects->isEmpty());
    }

    public function sort(): void
    {
        $projectGroupIterator = $this->children->getIterator();
        $projectGroupIterator->uasort(function (ProjectTreeNode $a, ProjectTreeNode $b) {
            return strnatcasecmp($a->getProjectGroup()->getName(), $b->getProjectGroup()->getName());
        });
        $this->children = new ArrayCollection(iterator_to_array($projectGroupIterator));

        $projectIterator = $this->projects->getIterator();
        $projectIterator->uasort(function (Project $a, Project $b) {
            return strnatcasecmp($a->getName(), $b->getName());
        });
        $this->projects = new ArrayCollection(iterator_to_array($projectIterator));

        foreach ($this->children as $child) {
            $child->sort();
        }
    }

    public function addProject(Project $project): self
    {
        if ($this->projects->contains($project)) {
            return $this;
        }

        $this->projects->add($project);
        $this->empty = false;

        return $this;
    }

    public function hasProjects(): bool
    {
        return !$this->projects->isEmpty();
    }

    public function getProjects(): Collection
    {
        return $this->projects;
    }

    /**
     * Compared to the hasProjects() method, thid method returns false,
     * even if the user cannot see the projects inside the node.
     *
     * @return bool
     */
    public function isEmpty(): bool
    {
        return ($this->empty);
    }

    public function setEmpty(bool $empty): self
    {
        $this->empty = $empty;

        return $this;
    }

    public function __clone()
    {
        $children = new ArrayCollection();
        foreach ($this->children as $child) {
            $children->add(clone $child);
        }
        $this->children = $children;

        $this->projects = clone $this->projects;
    }
}
