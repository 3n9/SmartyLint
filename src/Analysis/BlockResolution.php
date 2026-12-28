<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

/** Resolve one page at a time so unrelated templates cannot supply matching names. */
final class BlockResolution
{
    /** @var array<string,array{path:string,line:int,col:int}> Visible declarations for spelling suggestions. */
    public array $known = [];

    /** @var array<string,array<string,true>> Declaration path → names with a matching override. */
    public array $overridden = [];

    /** A rendered include may hide a target without adding overrides to the layout. */
    public bool $complete = true;
    public bool $overridesComplete = true;

    /** @var array<string,list<BlockScope>> Most specific override first. */
    private array $overrides = [];

    /** @var array<int,list<array{bool,array<string,bool>}>> Layout states already seen for each body. */
    private array $visited = [];

    /** @var array<string,bool> True if every registration of this template was conditional. */
    private array $conditionalOnly = [];

    private bool $renderingParent = false;

    public function __construct(private readonly TemplateGraph $graph, string $page)
    {
        $this->visitTemplate($page);
    }

    private function visitTemplate(string $path): void
    {
        // Smarty starts a separate inheritance tree when an executing parent
        // includes another extending layout. A blockless wrapper can instead
        // delegate initialization to the first included layout.
        if ($this->renderingParent && $this->graph->hasParent($path)) {
            return;
        }

        $chain = [];
        while ($this->graph->hasParent($path)) {
            if (isset($chain[$path]) || !$this->graph->hasCompleteLayout($path)) {
                $this->markIncompleteInheritance();
                return;
            }
            $chain[$path] = true;
            $this->registerOverrides($this->graph->blockScopes[$path]);
            $path = $this->graph->extends[$path];
        }

        if (!$this->graph->hasCompleteLayout($path)) {
            if ($chain !== []) {
                $this->markIncompleteInheritance();
            } else {
                $this->complete = false;
            }
            return;
        }
        // Initialization happens before any output, even for blocks below an include.
        if ($this->graph->blockDefinitions[$path] !== []) {
            $this->renderingParent = true;
        }
        $this->visitBody($this->graph->blockScopes[$path]);
    }

    private function markIncompleteInheritance(): void
    {
        $this->complete = false;
        $this->overridesComplete = false;
    }

    private function registerOverrides(BlockScope $scope, bool $conditional = false): void
    {
        // A later unconditional include can change nested registrations.
        // Revisit those edges without registering the same blocks twice.
        $previous = $this->conditionalOnly[$scope->path] ?? null;
        if ($previous === false || $previous === $conditional) {
            return;
        }
        $this->conditionalOnly[$scope->path] = $conditional;
        foreach ($scope->entries as $entry) {
            if ($entry instanceof BlockScope) {
                if ($entry->name === null) {
                    $this->markIncompleteInheritance();
                } elseif ($previous === null) {
                    $this->overrides[$entry->name][] = $entry;
                }
                continue;
            }

            // Top-level includes in a child register more overrides.
            $path = $entry['path'];
            if ($path === null || !$this->graph->hasCompleteLayout($path) || $this->graph->hasParent($path)) {
                $this->markIncompleteInheritance();
            } else {
                $this->registerOverrides($this->graph->blockScopes[$path], $conditional || $entry['conditional']);
            }
        }
    }

    private function visitBody(BlockScope $scope): void
    {
        $id = spl_object_id($scope);
        // Two branches may render the same root under different overrides.
        // The ordered registrations identify the override chain for this page.
        $state = [$this->renderingParent, $this->conditionalOnly];
        if (in_array($state, $this->visited[$id] ?? [], true)) {
            return;
        }
        $this->visited[$id][] = $state;
        foreach ($scope->entries as $entry) {
            if ($entry instanceof BlockScope) {
                $this->visitBlock($entry);
            } elseif ($entry['path'] === null) {
                $this->complete = false;
            } elseif ($entry['conditional'] && !$this->renderingParent) {
                // This include can select a layout. Keep its findings, but let
                // the next branch start with the original page's overrides.
                $overrides = $this->overrides;
                $registrations = $this->conditionalOnly;
                $this->visitTemplate($entry['path']);
                $this->overrides = $overrides;
                $this->conditionalOnly = $registrations;
                $this->renderingParent = false;
            } else {
                $this->visitTemplate($entry['path']);
            }
        }
    }

    private function visitBlock(BlockScope $block): void
    {
        $name = $block->name;
        if ($name === null || $name === '') {
            $this->complete = false;
            return;
        }
        $this->known[$name] ??= [
            'path' => $block->path,
            'line' => $block->tag->span->start->line,
            'col' => $block->tag->span->start->column,
        ];

        $overrides = $this->overrides[$name] ?? [];
        if ($overrides !== []) {
            $this->overridden[$block->path][$name] = true;
        } elseif ($block->hidden) {
            return;
        }

        $bodies = [$block];
        foreach (array_reverse($overrides) as $override) {
            if ($override->hidden) {
                continue;
            }
            // Smarty applies append/prepend around the selected child, even if a
            // descendant replaces this override. An explicit parent call runs
            // only if the body containing it survives.
            if ($override->appendsOrPrepends || end($bodies)->callsChild) {
                foreach ($bodies as $body) {
                    $this->visitBody($body);
                }
            }
            // The original body remains possible when a conditional override is skipped.
            if (!$override->callsParent && !$override->conditional && !$this->conditionalOnly[$override->path]) {
                $bodies = [];
            }
            $bodies[] = $override;
        }
        foreach ($bodies as $body) {
            $this->visitBody($body);
        }
    }
}
