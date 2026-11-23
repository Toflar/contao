<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\CoreBundle\Util;

/**
 * @internal
 *
 * @implements \IteratorAggregate<int|string, mixed>
 */
final class ArrayTree implements \IteratorAggregate
{
    private array $rootNode = [];

    private array $currentNode;

    private array $parentNodes = [];

    public function __construct()
    {
        $this->currentNode = &$this->rootNode;
    }

    public function addContentNode(mixed $content): void
    {
        $this->currentNode[] = $content;
    }

    public function prependContentNode(mixed $content): void
    {
        array_unshift($this->currentNode, $content);
    }

    public function enterChildNode(string|null $key = null): void
    {
        $this->parentNodes[] = &$this->currentNode;

        if (null !== $key && \array_key_exists($key, $this->currentNode)) {
            $childNode = &$this->currentNode[$key];
        } else {
            $childNode = [];
        }

        if (null !== $key) {
            $this->currentNode[$key] = &$childNode;
        } else {
            $this->currentNode[] = &$childNode;
        }

        $this->currentNode = &$childNode;
    }

    public function up(): void
    {
        if ([] === $this->parentNodes) {
            throw new \OutOfBoundsException('Cannot go up - already at root level.');
        }

        $this->currentNode = &$this->parentNodes[array_key_last($this->parentNodes)];

        array_pop($this->parentNodes);
    }

    public function &current(): self
    {
        $subTree = new self();
        $subTree->rootNode = &$this->currentNode;

        return $subTree;
    }

    /**
     * Return a new tree containing matching leaves, preserving branch paths and keys.
     *
     * @param callable(mixed $value, list<int|string> $branchPath): bool $predicate
     */
    public function filter(callable $predicate): self
    {
        return self::fromNodes($this->filterNodes($this->rootNode, [], $predicate));
    }

    /**
     * Return the first branch whose key matches, in depth-first order.
     *
     * @param callable(int|string $key): bool $predicate
     */
    public function findBranch(callable $predicate): self|null
    {
        foreach ($this->rootNode as $key => $node) {
            if (!\is_array($node)) {
                continue;
            }

            $branch = self::fromNodes($node);

            if ($predicate($key)) {
                return $branch;
            }

            $match = $branch->findBranch($predicate);

            if ($match) {
                return $match;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return $this->rootNode;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->rootNode);
    }

    private static function fromNodes(array $nodes): self
    {
        $tree = new self();
        $tree->rootNode = $nodes;

        return $tree;
    }

    private function filterNodes(array $nodes, array $branchPath, callable $predicate): array
    {
        $filtered = [];

        foreach ($nodes as $key => $value) {
            if (\is_array($value)) {
                $filtered[$key] = $this->filterNodes($value, [...$branchPath, $key], $predicate);
            } elseif ($predicate($value, $branchPath)) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }
}
