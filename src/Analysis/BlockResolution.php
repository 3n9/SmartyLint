<?php

declare(strict_types=1);

namespace SmartyLint\Analysis;

/** Resolve one page at a time so unrelated templates cannot supply matching names. */
final class BlockResolution
{
    private const MAX_LAYOUTS_PER_PAGE = 1024;

    /** @var array<string,array{path:string,line:int,col:int}> Visible declarations for spelling suggestions. */
    public array $known = [];

    /** @var array<string,array<string,true>> Declaration path → names with a matching override. */
    public array $overridden = [];

    /** A rendered include may hide a target without adding overrides to the layout. */
    public bool $complete = true;
    public bool $overridesComplete = true;

    /** @var array<string,list<BlockScope>> Most specific override first. */
    private array $overrides = [];

    /** @var array<string,array<int,array<int,true>>> Layout → rendering phase → visited body IDs. */
    private array $visited = [];

    private string $layoutKey = '';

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
        if ($chain !== []) {
            // Order matters when several templates override the same name.
            $this->layoutKey = serialize($this->conditionalOnly);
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
        $phase = (int) $this->renderingParent;
        if (isset($this->visited[$this->layoutKey][$phase][$id])) {
            return;
        }
        // A blockless wrapper can double the number of layouts at every
        // level. Plain includes and blocks share the active layout's key.
        if (!isset($this->visited[$this->layoutKey]) && count($this->visited) >= self::MAX_LAYOUTS_PER_PAGE) {
            $this->markIncompleteInheritance();
            return;
        }
        $this->visited[$this->layoutKey][$phase][$id] = true;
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
                $layoutKey = $this->layoutKey;
                $this->visitTemplate($entry['path']);
                $this->overrides = $overrides;
                $this->conditionalOnly = $registrations;
                $this->layoutKey = $layoutKey;
                $this->renderingParent = false;
            } else {
                $this->visitTemplate($entry['path']);
            }
        }
    }

    private function isConditional(BlockScope $override): bool
    {
        return $override->conditional || $this->conditionalOnly[$override->path];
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

        // Overrides are stored most specific first. A hidden block needs a
        // child, and that child may itself be conditional.
        $firstRequired = $firstParentUse = count($overrides);
        foreach ($overrides as $index => $override) {
            // A hidden child can be the most specific registered override.
            // It activates its parent, then falls back to that parent's body.
            if ($override->hidden || $override->callsParent || $override->appendsOrPrepends) {
                $firstParentUse = min($firstParentUse, $index);
            }
            if (!$this->isConditional($override)) {
                $firstRequired = $index;
                break;
            }
        }
        $bodies = [$block];
        foreach (array_reverse($overrides, true) as $index => $override) {
            if ($override->hidden && $index === 0) {
                continue;
            }
            // Smarty applies append/prepend around the selected child, even if a
            // descendant replaces this override. An explicit parent call runs
            // only if the body containing it survives.
            $canLoseChild = $override->hidden && $index <= $firstRequired;
            if ($override->appendsOrPrepends || end($bodies)->callsChild || $canLoseChild) {
                foreach ($bodies as $body) {
                    $this->visitBody($body);
                }
            }
            // If all children are optional, skipping them restores the base.
            // Keep the hidden body if it wraps a child or a child can use it.
            if ($canLoseChild && !$override->callsChild && $index <= $firstParentUse) {
                continue;
            }
            // The original body remains possible when a conditional override is skipped.
            if (!$override->callsParent && !$this->isConditional($override)) {
                $bodies = [];
            }
            $bodies[] = $override;
        }
        foreach ($bodies as $body) {
            $this->visitBody($body);
        }
    }
}
