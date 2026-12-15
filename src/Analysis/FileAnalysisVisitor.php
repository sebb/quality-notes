<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeVisitorAbstract;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Snapshot\MethodHotspot;

final class FileAnalysisVisitor extends NodeVisitorAbstract
{
    private ComplexityAccumulator $accumulator;
    private int $classCount = 0;
    private ?string $firstClassName = null;
    private int $firstClassStartLine = 1;

    /** @var list<string> */
    private array $propertyNameStack = [];

    /** @var list<array{methodName: string, line: int, value: float}> */
    private array $rawHotspots = [];

    public function __construct(
        private readonly CyclomaticComplexityCalculator $cyclomaticCalculator,
        private readonly CognitiveComplexityCalculator $cognitiveCalculator,
        int $ncloc,
    ) {
        $this->accumulator = new ComplexityAccumulator(ncloc: $ncloc);
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof ClassLike && $node->name !== null) {
            $this->enterClassLike($node, $node->name);

            return null;
        }

        if ($node instanceof Property && $node->hooks !== []) {
            $this->pushPropertyName($node);

            return null;
        }

        if ($node instanceof Param && $node->hooks !== []) {
            $this->pushParamName($node);

            return null;
        }

        return null;
    }

    private function enterClassLike(ClassLike $node, Identifier $name): void
    {
        ++$this->classCount;
        if ($this->classCount === 1) {
            $fqcn = trim($node->namespacedName?->toString() ?? $name->toString());
            $this->firstClassName = $fqcn !== '' ? ltrim($fqcn, '\\') : null;
            $this->firstClassStartLine = max(1, $node->getStartLine());
        }
    }

    private function pushPropertyName(Property $node): void
    {
        $this->propertyNameStack[] = $node->props !== [] ? $node->props[0]->name->toString() : '';
    }

    private function pushParamName(Param $node): void
    {
        $this->propertyNameStack[] = $node->var instanceof Variable && is_string($node->var->name)
            ? $node->var->name
            : '';
    }

    public function leaveNode(Node $node): ?int
    {
        if (($node instanceof Property || $node instanceof Param) && $node->hooks !== []) {
            array_pop($this->propertyNameStack);

            return null;
        }

        if ($node instanceof ClassMethod) {
            $this->leaveClassMethod($node);

            return null;
        }

        if ($node instanceof Function_) {
            $this->leaveFunction($node);

            return null;
        }

        if ($node instanceof PropertyHook) {
            $this->leavePropertyHook($node);
        }

        return null;
    }

    private function leaveClassMethod(ClassMethod $node): void
    {
        if ($node->stmts === null) {
            return;
        }

        $methodName = $node->name->toString();
        $cyclomatic = $this->cyclomaticCalculator->calculateMethod($node->stmts);
        $cognitive = $this->cognitiveCalculator->calculateMethod($node->stmts, $methodName, isMethod: true);
        $this->recordCallable($methodName, max(1, $node->getStartLine()), $cyclomatic, $cognitive);
    }

    private function leaveFunction(Function_ $node): void
    {
        $name = $node->namespacedName?->toString() ?? $node->name->toString();
        $cyclomatic = $this->cyclomaticCalculator->calculateMethod($node->stmts);
        $cognitive = $this->cognitiveCalculator->calculateMethod($node->stmts, $name, isMethod: false);
        $this->recordCallable($name, max(1, $node->getStartLine()), $cyclomatic, $cognitive);
    }

    private function leavePropertyHook(PropertyHook $node): void
    {
        if ($node->body === null) {
            return;
        }

        $stmts = is_array($node->body) ? $node->body : [new Expression($node->body)];
        $cyclomatic = $this->cyclomaticCalculator->calculateMethod($stmts);
        $cognitive = $this->cognitiveCalculator->calculateMethod($stmts, null, isMethod: true);
        $propName = $this->propertyNameStack !== []
            ? $this->propertyNameStack[array_key_last($this->propertyNameStack)]
            : '';
        $hookName = $node->name->toString();
        $displayName = $propName !== '' ? sprintf('$%s::%s', $propName, $hookName) : $hookName;
        $this->recordCallable($displayName, max(1, $node->getStartLine()), $cyclomatic, $cognitive);
    }

    public function getAccumulator(): ComplexityAccumulator
    {
        return $this->accumulator;
    }

    public function getClassCount(): int
    {
        return $this->classCount;
    }

    public function resolveItemKey(string $relativePath): string
    {
        if ($this->classCount === 1 && $this->firstClassName !== null) {
            return $this->firstClassName;
        }

        return $relativePath;
    }

    public function getClassStartLine(): int
    {
        return $this->classCount === 1 ? $this->firstClassStartLine : 1;
    }

    /**
     * @return list<MethodHotspot>
     */
    public function getHotspots(string $itemKey, string $relativePath): array
    {
        return array_map(
            static fn (array $hotspot): MethodHotspot => new MethodHotspot(
                itemKey: $itemKey,
                methodName: $hotspot['methodName'],
                path: $relativePath,
                line: $hotspot['line'],
                value: $hotspot['value'],
            ),
            $this->rawHotspots,
        );
    }

    private function recordCallable(string $methodName, int $line, int $cyclomatic, int $cognitive): void
    {
        $this->accumulator = $this->accumulator->withCallable($cyclomatic, $cognitive);

        if ($cognitive > ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD) {
            $this->rawHotspots[] = [
                'methodName' => $methodName,
                'line' => $line,
                'value' => (float) $cognitive,
            ];
        }
    }
}
