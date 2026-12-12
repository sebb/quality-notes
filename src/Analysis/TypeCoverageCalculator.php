<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;

final readonly class TypeCoverageCalculator
{
    public function __construct(?NodeFinder $nodeFinder = null)
    {
        unset($nodeFinder);
    }

    public function createVisitor(): TypeCoverageVisitor
    {
        return new TypeCoverageVisitor();
    }

    /**
     * @param array<array-key, Stmt> $stmts
     */
    public function calculateFile(array $stmts): TypeCoverageMetrics
    {
        $visitor = $this->createVisitor();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->toMetrics();
    }
}
