<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpParser\Node;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeVisitorAbstract;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;

final class TypeCoverageVisitor extends NodeVisitorAbstract
{
    private const array RETURNLESS_METHODS = ['__construct', '__destruct', '__clone'];

    private int $paramsTyped = 0;
    private int $paramsTotal = 0;
    private int $paramsMixed = 0;

    private int $returnsTyped = 0;
    private int $returnsTotal = 0;
    private int $returnsMixed = 0;

    private int $propertiesTyped = 0;
    private int $propertiesTotal = 0;
    private int $propertiesMixed = 0;

    private int $constantsTyped = 0;
    private int $constantsTotal = 0;
    private int $constantsMixed = 0;

    /** @var list<?Node> */
    private array $propertyTypeStack = [];

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Property) {
            $this->enterProperty($node);
        } elseif ($node instanceof ClassConst) {
            $this->enterClassConst($node);
        } elseif ($node instanceof Param) {
            $this->enterParam($node);
        } elseif ($node instanceof FunctionLike) {
            $this->countFunctionLike($node);
        }

        return null;
    }

    private function enterProperty(Property $node): void
    {
        $count = count($node->props);
        $this->propertiesTotal += $count;
        if ($node->type !== null) {
            $this->propertiesTyped += $count;
            if ($this->isMixedType($node->type)) {
                $this->propertiesMixed += $count;
            }
        }

        if ($node->hooks !== []) {
            $this->propertyTypeStack[] = $node->type;
        }
    }

    private function enterClassConst(ClassConst $node): void
    {
        $count = count($node->consts);
        $this->constantsTotal += $count;
        if ($node->type !== null) {
            $this->constantsTyped += $count;
            if ($this->isMixedType($node->type)) {
                $this->constantsMixed += $count;
            }
        }
    }

    private function enterParam(Param $node): void
    {
        if ($node->hooks !== []) {
            $this->propertyTypeStack[] = $node->type;
        }
    }

    public function leaveNode(Node $node): ?int
    {
        if (($node instanceof Property || $node instanceof Param) && $node->hooks !== []) {
            array_pop($this->propertyTypeStack);
        }

        return null;
    }

    public function toMetrics(): TypeCoverageMetrics
    {
        return TypeCoverageMetrics::fromBuckets(
            params: new TypeBucket($this->paramsTyped, $this->paramsTotal, mixed: $this->paramsMixed),
            returns: new TypeBucket($this->returnsTyped, $this->returnsTotal, mixed: $this->returnsMixed),
            properties: new TypeBucket($this->propertiesTyped, $this->propertiesTotal, mixed: $this->propertiesMixed),
            constants: new TypeBucket($this->constantsTyped, $this->constantsTotal, mixed: $this->constantsMixed),
        );
    }

    private function countFunctionLike(FunctionLike $functionLike): void
    {
        if ($functionLike instanceof PropertyHook) {
            $this->countPropertyHook($functionLike);

            return;
        }

        $this->countParameters($functionLike);
        $this->countReturn($functionLike);
    }

    private function countPropertyHook(PropertyHook $hook): void
    {
        $isSetHook = $hook->name->toLowerString() === 'set';
        $enclosingPropertyType = $this->propertyTypeStack !== []
            ? $this->propertyTypeStack[array_key_last($this->propertyTypeStack)]
            : null;

        foreach ($hook->params as $param) {
            $effectiveType = $param->type ?? ($isSetHook ? $enclosingPropertyType : null);
            $this->countParamType($effectiveType);
        }
    }

    private function countParamType(?Node $type): void
    {
        ++$this->paramsTotal;

        if ($type !== null) {
            ++$this->paramsTyped;
            if ($this->isMixedType($type)) {
                ++$this->paramsMixed;
            }
        }
    }

    private function countParameters(FunctionLike $functionLike): void
    {
        foreach ($functionLike->getParams() as $param) {
            $this->countParameter($param);
        }
    }

    private function countParameter(Param $param): void
    {
        $isTyped = $param->type !== null ? 1 : 0;
        $isMixed = $this->isMixedType($param->type) ? 1 : 0;

        if ($param->isPromoted()) {
            ++$this->propertiesTotal;
            $this->propertiesTyped += $isTyped;
            $this->propertiesMixed += $isMixed;
        } else {
            ++$this->paramsTotal;
            $this->paramsTyped += $isTyped;
            $this->paramsMixed += $isMixed;
        }
    }

    private function countReturn(FunctionLike $functionLike): void
    {
        if (
            $functionLike instanceof ClassMethod
            && in_array(strtolower($functionLike->name->toString()), self::RETURNLESS_METHODS, true)
        ) {
            return;
        }

        $returnType = $functionLike->getReturnType();
        ++$this->returnsTotal;

        if ($returnType !== null) {
            ++$this->returnsTyped;
            if ($this->isMixedType($returnType)) {
                ++$this->returnsMixed;
            }
        }
    }

    private function isMixedType(?Node $type): bool
    {
        return $type instanceof Identifier && strtolower($type->name) === 'mixed';
    }
}
