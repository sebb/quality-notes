<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;

final class ComplexityCalculatorTest extends TestCase
{
    private CyclomaticComplexityCalculator $cyclomatic;
    private CognitiveComplexityCalculator $cognitive;

    protected function setUp(): void
    {
        $this->cyclomatic = new CyclomaticComplexityCalculator();
        $this->cognitive = new CognitiveComplexityCalculator();
    }

    public function testSimpleLinearMethod(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function add(int $a, int $b): int
            {
                return $a + $b;
            }
        }
        PHP);

        self::assertSame(1, $cyc);
        self::assertSame(0, $cog);
    }

    public function testFlatSwitchAndMatchContrastCyclomaticAndCognitive(): void
    {
        [$switchCyc, $switchCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function mapSwitch(int $x): int
            {
                switch ($x) {
                    case 1: return 10;
                    case 2: return 20;
                    case 3: return 30;
                    case 4: return 40;
                    default: return 0;
                }
            }
        }
        PHP);

        self::assertSame(5, $switchCyc);
        self::assertSame(1, $switchCog);

        [$matchCyc, $matchCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function mapMatch(int $x): int
            {
                return match ($x) {
                    1 => 10,
                    2 => 20,
                    3 => 30,
                    4 => 40,
                    default => 0,
                };
            }
        }
        PHP);

        self::assertSame(5, $matchCyc);
        self::assertSame(1, $matchCog);
    }

    public function testNestedLoopsAndTryCatch(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function process(array $items, bool $flag): int
            {
                try {
                    foreach ($items as $item) {
                        if ($item > 0) {
                            return $item;
                        }
                    }
                } catch (\Throwable $e) {
                    if ($flag) {
                        return -1;
                    }
                }

                return 0;
            }
        }
        PHP);

        self::assertSame(5, $cyc);
        self::assertSame(6, $cog);
    }

    public function testHybridElseIfAndBracedElseIfDifference(): void
    {
        [$hybridCyc, $hybridCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function branch(bool $a, bool $b): int
            {
                if ($a) {
                    return 1;
                } else if ($b) {
                    return 2;
                }

                return 0;
            }
        }
        PHP);

        self::assertSame(3, $hybridCyc);
        self::assertSame(2, $hybridCog);

        [$bracedCyc, $bracedCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function bracedBranch(bool $a, bool $b, bool $c): int
            {
                if ($a) {
                    return 1;
                } elseif ($b) {
                    return 2;
                } else {
                    if ($c) {
                        return 3;
                    } else {
                        return 4;
                    }
                }
            }
        }
        PHP);

        // SonarSource: if (+1) + elseif (+1) + else (+1) + nested if (+1 +1 nesting=2) + inner else (+1) = 6
        self::assertSame(4, $bracedCyc);
        self::assertSame(6, $bracedCog);

        [$bracedSimpleCyc, $bracedSimpleCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function bracedSimple(bool $a, bool $b): int
            {
                if ($a) {
                    return 1;
                } else {
                    if ($b) {
                        return 2;
                    }
                }

                return 0;
            }
        }
        PHP);

        // SonarSource: if (+1) + else (+1) + nested if (+2) = 4
        self::assertSame(3, $bracedSimpleCyc);
        self::assertSame(4, $bracedSimpleCog);
    }

    public function testBooleanOperatorSequences(): void
    {
        [$cycSame, $cogSame] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function sameOps(bool $a, bool $b, bool $c): bool
            {
                return $a && $b && $c;
            }
        }
        PHP);

        self::assertSame(3, $cycSame);
        self::assertSame(1, $cogSame);

        [$cycMixed, $cogMixed] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function mixedOps(bool $a, bool $b, bool $c, bool $d): bool
            {
                return $a && $b || $c && $d;
            }
        }
        PHP);

        self::assertSame(4, $cycMixed);
        self::assertSame(3, $cogMixed);
    }

    public function testClosuresAndArrowFunctionsIncreaseNesting(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function callbacks(): void
            {
                $fn = function (int $x): int {
                    if ($x > 0) {
                        return $x;
                    }
                    return 0;
                };
                $arrow = fn (int $y): int => $y > 0 ? 1 : 0;
            }
        }
        PHP);

        self::assertSame(3, $cyc);
        self::assertSame(4, $cog);
    }

    public function testMultilevelJumpsGotoAndDirectRecursion(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function recurse(int $n): int
            {
                for ($i = 0; $i < 3; ++$i) {
                    for ($j = 0; $j < 3; ++$j) {
                        if ($i === $j) {
                            continue 2;
                        }
                        if ($j > 5) {
                            break 2;
                        }
                    }
                }

                if ($n > 0) {
                    return $this->recurse($n - 1);
                }

                goto done;
                done:
                return 0;
            }
        }
        PHP);

        self::assertSame(6, $cyc);
        self::assertSame(14, $cog);
    }

    public function testStandaloneFunctionRecursion(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php
        function fact(int $n): int
        {
            return $n <= 1 ? 1 : $n * fact($n - 1);
        }
        PHP);
        self::assertNotNull($ast);

        $fn = (new NodeFinder())->findFirstInstanceOf($ast, Function_::class);
        self::assertInstanceOf(Function_::class, $fn);

        self::assertSame(2, $this->cyclomatic->calculateMethod($fn->stmts));
        self::assertSame(2, $this->cognitive->calculateMethod($fn->stmts, $fn->name->toString(), isMethod: false));
    }

    public function testWhileDoWhileAnonymousClassAndStaticRecursion(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public static function walk(int $n): int
            {
                while ($n > 10) {
                    --$n;
                }

                do {
                    ++$n;
                } while ($n < 0);

                // Anonymous class method is scored independently by SourceAnalyzer, not counted inside walk()
                $helper = new class {
                    public function check(bool $flag): int
                    {
                        if ($flag) {
                            return 1;
                        }

                        return 0;
                    }
                };

                if ($n > 1) {
                    return self::walk($n - 1);
                }

                return $helper->check(true);
            }
        }
        PHP);

        self::assertSame(4, $cyc);
        self::assertSame(4, $cog);
    }

    public function testNestedNamedFunctionDoesNotDoubleCount(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php
        function outer(bool $a): int
        {
            function inner(bool $b): int
            {
                return $b ? 1 : 0;
            }

            return ($a ? 1 : 0) + inner($a);
        }
        PHP);
        self::assertNotNull($ast);

        $functions = (new NodeFinder())->findInstanceOf($ast, Function_::class);
        self::assertCount(2, $functions);

        // outer: only counts its own ternary (+1); inner is NOT included inside outer
        self::assertSame(2, $this->cyclomatic->calculateMethod($functions[0]->stmts));
        self::assertSame(1, $this->cognitive->calculateMethod($functions[0]->stmts, null, isMethod: false));

        // inner: counts its own ternary (+1)
        self::assertSame(2, $this->cyclomatic->calculateMethod($functions[1]->stmts));
        self::assertSame(1, $this->cognitive->calculateMethod($functions[1]->stmts, 'inner', isMethod: false));
    }

    public function testCrossNamespaceFunctionCallIsNotCountedAsRecursion(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php

        namespace A;

        function f(int $n): int
        {
            return \B\f($n) + f($n - 1) + \A\f($n - 2);
        }
        PHP);
        self::assertNotNull($ast);

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        /** @var array<array-key, \PhpParser\Node\Stmt> $resolved */
        $resolved = $traverser->traverse($ast);

        $fn = (new NodeFinder())->findFirstInstanceOf($resolved, Function_::class);
        self::assertInstanceOf(Function_::class, $fn);

        // Only f() and \A\f() match A\f; \B\f() does not
        self::assertSame(
            2,
            $this->cognitive->calculateMethod($fn->stmts, $fn->namespacedName?->toString(), isMethod: false),
        );
    }

    public function testFirstClassCallablesDoNotAddRecursionPoints(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse(<<<'PHP'
        <?php
        function fact(int $n): int
        {
            $f = fact(...);
            return $n <= 1 ? 1 : $n * fact($n - 1);
        }
        PHP);
        self::assertNotNull($ast);

        $fn = (new NodeFinder())->findFirstInstanceOf($ast, Function_::class);
        self::assertInstanceOf(Function_::class, $fn);

        // Ternary (+1) + real recursive call (+1); fact(...) closure adds nothing
        self::assertSame(
            2,
            $this->cognitive->calculateMethod($fn->stmts, $fn->name->toString(), isMethod: false),
        );

        [, $methodCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function fact(int $n): int
            {
                $f = $this->fact(...);
                return $n <= 1 ? 1 : $n * $this->fact($n - 1);
            }
        }
        PHP);
        self::assertSame(2, $methodCog);

        [, $staticCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public static function fact(int $n): int
            {
                $f = self::fact(...);
                return $n <= 1 ? 1 : $n * self::fact($n - 1);
            }
        }
        PHP);
        self::assertSame(2, $staticCog);
    }

    public function testIndependentBooleanExpressionsDoNotShareChainState(): void
    {
        // echo arguments: two separate chains -> 2
        [, $echoCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c, bool $d): void
            {
                echo $a && $b, $c && $d;
            }
        }
        PHP);
        self::assertSame(2, $echoCog);

        // for condition list: nesting (+1) + two separate chains (+2)
        [, $forCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c, bool $d): void
            {
                for (; $a && $b, $c && $d;) {
                }
            }
        }
        PHP);
        self::assertSame(3, $forCog);

        // for init and update lists: two chains each
        [, $forPartsCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c, bool $d): void
            {
                for ($a && $b, $c && $d; ; $a || $b, $c || $d) {
                }
            }
        }
        PHP);
        self::assertSame(5, $forPartsCog);

        // match arms: match (+1) + one point per independent arm condition
        [, $matchCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): string
            {
                return match (true) {
                    $a && $b => 'ab',
                    $c && $a => 'ca',
                    default => 'none',
                };
            }
        }
        PHP);
        self::assertSame(3, $matchCog);
    }

    public function testAlternatingBooleanChainsAndLogicalXor(): void
    {
        [$orAndOrCyc, $orAndOrCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c, bool $d): bool
            {
                return $a || $b && $c || $d;
            }
        }
        PHP);
        self::assertSame(4, $orAndOrCyc);
        self::assertSame(3, $orAndOrCog);

        [$orChainCyc, $orChainCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): bool
            {
                return $a || $b || $c;
            }
        }
        PHP);
        self::assertSame(3, $orChainCyc);
        self::assertSame(1, $orChainCog);

        [, $xorSingleCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b): bool
            {
                return $a xor $b;
            }
        }
        PHP);
        self::assertSame(1, $xorSingleCog);

        [, $xorChainCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): bool
            {
                return $a xor $b xor $c;
            }
        }
        PHP);
        self::assertSame(1, $xorChainCog);

        [, $andXorCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): bool
            {
                return $a && $b xor $c;
            }
        }
        PHP);
        self::assertSame(2, $andXorCog);

        [, $mixedXorCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c, bool $d): bool
            {
                return $a || $b xor $c && $d;
            }
        }
        PHP);
        self::assertSame(3, $mixedXorCog);
    }

    public function testBooleanNotAndNestedCallsInBooleanChains(): void
    {
        [, $unaryNotCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): bool
            {
                return $a && !$b && $c;
            }
        }
        PHP);
        self::assertSame(1, $unaryNotCog);

        [, $negatedOrCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): bool
            {
                return !($a || $b) || $c;
            }
        }
        PHP);
        self::assertSame(2, $negatedOrCog);

        [, $negatedAndCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $c): bool
            {
                return $a && !($b && $c);
            }
        }
        PHP);
        self::assertSame(2, $negatedAndCog);

        [, $nestedCallCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function check(bool $a, bool $b, bool $x, bool $y): bool
            {
                return $a && foo($x || $y) && $b;
            }
        }
        PHP);
        self::assertSame(2, $nestedCallCog);
    }

    public function testPropertyHookAndClassLikeBoundariesDoNotLeakIntoEnclosingMethod(): void
    {
        [$ctorCyc, $ctorCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function __construct(
                public string $name {
                    set (string $value) {
                        if ($value !== '') {
                            $this->name = $value;
                        }
                    }
                },
            ) {
            }
        }
        PHP);
        self::assertSame(1, $ctorCyc);
        self::assertSame(0, $ctorCog);

        [$methodCyc, $methodCog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            public function make(): object
            {
                return new class {
                    public string $label = '' {
                        set {
                            $this->label = $value !== '' ? $value : 'default';
                        }
                    }
                };
            }
        }
        PHP);
        self::assertSame(1, $methodCyc);
        self::assertSame(0, $methodCog);
    }

    public function testDirectRecursionIgnoresNonCallNodes(): void
    {
        [$cyc, $cog] = $this->measureMethod(<<<'PHP'
        <?php
        class Demo {
            private int $recurse = 0;

            public function recurse(int $n): int
            {
                $recurse = $this->recurse;
                if ($n > 0) {
                    return $this->recurse($n - 1);
                }

                return $recurse;
            }
        }
        PHP);

        self::assertSame(2, $cyc);
        self::assertSame(2, $cog);
    }

    /**
     * @return array{int, int}
     */
    private function measureMethod(string $code): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        self::assertNotNull($ast);

        $method = (new NodeFinder())->findFirstInstanceOf($ast, ClassMethod::class);
        self::assertInstanceOf(ClassMethod::class, $method);
        self::assertNotNull($method->stmts);

        return [
            $this->cyclomatic->calculateMethod($method->stmts),
            $this->cognitive->calculateMethod($method->stmts, $method->name->toString(), isMethod: true),
        ];
    }
}
