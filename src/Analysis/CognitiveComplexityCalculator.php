<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\LogicalXor;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\While_;

final readonly class CognitiveComplexityCalculator
{
    /**
     * @param array<array-key, Stmt> $stmts
     */
    public function calculateMethod(array $stmts, ?string $functionName = null, bool $isMethod = true): int
    {
        return $this->visitSubtree($stmts, nesting: 0, functionName: $functionName, isMethod: $isMethod);
    }

    private function visitSubtree(
        mixed $value,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        $lastBooleanKind = null;

        return $this->visitValue($value, $nesting, $functionName, $isMethod, $lastBooleanKind);
    }

    private function visitValue(
        mixed $value,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string &$lastBooleanKind,
    ): int {
        if ($value instanceof Node) {
            return $this->visitNode($value, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        if (is_array($value)) {
            return $this->visitNodes($value, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        return 0;
    }

    /**
     * @param array<array-key, mixed> $nodes
     */
    private function visitNodes(
        array $nodes,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string &$lastBooleanKind,
    ): int {
        $score = 0;

        foreach ($nodes as $node) {
            // Each sibling is an independent expression: a boolean chain ends at
            // the array boundary (e.g. comma-separated for(;;) conditions).
            $lastBooleanKind = null;
            $score += $this->visitValue($node, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        return $score;
    }

    private function visitNode(
        Node $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string &$lastBooleanKind,
    ): int {
        if ($node instanceof ClassLike || $node instanceof Function_ || $node instanceof PropertyHook) {
            return 0;
        }

        return match ($node::class) {
            If_::class, Switch_::class, Match_::class, For_::class, Foreach_::class,
            While_::class, Do_::class, Catch_::class, Ternary::class => $this->visitControlStructure($node, $nesting, $functionName, $isMethod),
            Closure::class, ArrowFunction::class => $this->visitClosureLike($node, $nesting, $functionName, $isMethod),
            Goto_::class, Break_::class, Continue_::class => $this->visitTrivialNode($node),
            BooleanAnd::class, LogicalAnd::class, BooleanOr::class, LogicalOr::class,
            LogicalXor::class, BooleanNot::class => $this->visitBooleanNode($node, $nesting, $functionName, $isMethod, $lastBooleanKind),
            MethodCall::class, StaticCall::class, FuncCall::class => $this->visitCallNode($node, $nesting, $functionName, $isMethod),
            default => $this->visitDefaultNode($node, $nesting, $functionName, $isMethod),
        };
    }

    private function visitControlStructure(
        If_|Switch_|Match_|For_|Foreach_|While_|Do_|Catch_|Ternary $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        return match ($node::class) {
            If_::class => $this->visitIf($node, $nesting, $functionName, $isMethod, isElseIf: false),
            Switch_::class => 1 + $nesting
                + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->cases, $nesting + 1, $functionName, $isMethod),
            Match_::class => 1 + $nesting
                + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->arms, $nesting + 1, $functionName, $isMethod),
            For_::class => 1 + $nesting
                + $this->visitSubtree($node->init, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->loop, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod),
            Foreach_::class => 1 + $nesting
                + $this->visitSubtree($node->expr, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->keyVar, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->valueVar, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod),
            While_::class => 1 + $nesting
                + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod),
            Do_::class => 1 + $nesting
                + $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod)
                + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod),
            Catch_::class => 1 + $nesting
                + $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod),
            Ternary::class => 1 + $nesting
                + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($node->if, $nesting + 1, $functionName, $isMethod)
                + $this->visitSubtree($node->else, $nesting + 1, $functionName, $isMethod),
            default => 0,
        };
    }

    private function visitClosureLike(
        Closure|ArrowFunction $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        return match ($node::class) {
            Closure::class => $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod),
            ArrowFunction::class => $this->visitSubtree($node->expr, $nesting + 1, $functionName, $isMethod),
            default => 0,
        };
    }

    private function visitTrivialNode(Goto_|Break_|Continue_ $node): int
    {
        if ($node instanceof Goto_) {
            return 1;
        }

        return $node->num instanceof Int_ && $node->num->value > 1 ? 1 : 0;
    }

    private function visitBooleanNode(
        BooleanAnd|LogicalAnd|BooleanOr|LogicalOr|LogicalXor|BooleanNot $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string &$lastBooleanKind,
    ): int {
        if ($node instanceof BooleanNot) {
            return $this->visitBooleanNot($node, $nesting, $functionName, $isMethod, $lastBooleanKind);
        }

        $kind = match ($node::class) {
            BooleanAnd::class, LogicalAnd::class => 'and',
            BooleanOr::class, LogicalOr::class => 'or',
            default => 'xor',
        };

        return $this->visitBooleanOp($node, $kind, $nesting, $functionName, $isMethod, $lastBooleanKind);
    }

    private function visitBooleanOp(
        BinaryOp $node,
        string $kind,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string &$lastBooleanKind,
    ): int {
        $score = $this->visitValue($node->left, $nesting, $functionName, $isMethod, $lastBooleanKind);

        if ($lastBooleanKind !== $kind) {
            ++$score;
            $lastBooleanKind = $kind;
        }

        return $score + $this->visitValue($node->right, $nesting, $functionName, $isMethod, $lastBooleanKind);
    }

    private function visitBooleanNot(
        BooleanNot $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        ?string &$lastBooleanKind,
    ): int {
        $innerKind = null;
        $score = $this->visitValue($node->expr, $nesting, $functionName, $isMethod, $innerKind);

        if ($innerKind !== null) {
            $lastBooleanKind = null;
        }

        return $score;
    }

    private function visitCallNode(
        MethodCall|StaticCall|FuncCall $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        $score = ($functionName !== null && $functionName !== '' && $this->isDirectRecursion($node, $functionName, $isMethod))
            ? 1
            : 0;

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $score += $this->visitSubtree($node->{$subNodeName}, $nesting, $functionName, $isMethod);
        }

        return $score;
    }

    private function visitDefaultNode(
        Node $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        $score = 0;

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $score += $this->visitSubtree($node->{$subNodeName}, $nesting, $functionName, $isMethod);
        }

        return $score;
    }

    private function visitIf(
        If_ $node,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
        bool $isElseIf,
    ): int {
        $score = ($isElseIf ? 1 : 1 + $nesting)
            + $this->visitSubtree($node->cond, $nesting, $functionName, $isMethod)
            + $this->visitSubtree($node->stmts, $nesting + 1, $functionName, $isMethod);

        foreach ($node->elseifs as $elseif) {
            $score += 1
                + $this->visitSubtree($elseif->cond, $nesting, $functionName, $isMethod)
                + $this->visitSubtree($elseif->stmts, $nesting + 1, $functionName, $isMethod);
        }

        if ($node->else !== null) {
            $score += $this->visitElse($node->else, $nesting, $functionName, $isMethod);
        }

        return $score;
    }

    private function visitElse(
        Else_ $else,
        int $nesting,
        ?string $functionName,
        bool $isMethod,
    ): int {
        if (
            count($else->stmts) === 1
            && $else->stmts[0] instanceof If_
            && $else->getEndTokenPos() >= 0
            && $else->getEndTokenPos() === $else->stmts[0]->getEndTokenPos()
        ) {
            return $this->visitIf($else->stmts[0], $nesting, $functionName, $isMethod, isElseIf: true);
        }

        return 1 + $this->visitSubtree($else->stmts, $nesting + 1, $functionName, $isMethod);
    }

    private function isDirectRecursion(MethodCall|StaticCall|FuncCall $node, string $functionName, bool $isMethod): bool
    {
        if ($node->isFirstClassCallable()) {
            return false;
        }

        $target = strtolower(ltrim($functionName, '\\'));

        if ($isMethod && $node instanceof MethodCall) {
            return $node->var instanceof Variable
                && $node->var->name === 'this'
                && $node->name instanceof Identifier
                && strtolower($node->name->toString()) === $target;
        }

        if ($isMethod && $node instanceof StaticCall) {
            return $node->class instanceof Name
                && in_array(strtolower($node->class->toString()), ['self', 'static'], true)
                && $node->name instanceof Identifier
                && strtolower($node->name->toString()) === $target;
        }

        if (!$isMethod && $node instanceof FuncCall && $node->name instanceof Name) {
            $resolvedName = $node->name->getAttribute('namespacedName');
            $calledName = $resolvedName instanceof Name
                ? $resolvedName->toString()
                : $node->name->toString();

            return strtolower(ltrim($calledName, '\\')) === $target;
        }

        return false;
    }
}
