<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Analysis;

use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Error;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;
use Sebb\QualityNotes\Analysis\FileAnalysisVisitor;

final class FileAnalysisVisitorTest extends TestCase
{
    public function testHandlesStandalonePropertyHookAndMalformedParamHookWithoutPropertyName(): void
    {
        $visitor = new FileAnalysisVisitor(
            new CyclomaticComplexityCalculator(),
            new CognitiveComplexityCalculator(),
            ncloc: 10,
        );

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);

        $deepBody = [
            new If_(new Variable('a'), [
                'stmts' => [
                    new If_(new Variable('b'), [
                        'stmts' => [
                            new If_(new Variable('c'), [
                                'stmts' => [
                                    new If_(new Variable('d'), [
                                        'stmts' => [
                                            new If_(
                                                new BooleanAnd(
                                                    new Variable('e'),
                                                    new BooleanOr(new Variable('f'), new ConstFetch(new Name('true'))),
                                                ),
                                                ['stmts' => [new Return_(new Variable('e'))]],
                                            ),
                                        ],
                                    ]),
                                ],
                            ]),
                        ],
                    ]),
                ],
            ]),
        ];

        $standaloneHook = new PropertyHook(
            name: new Identifier('set'),
            body: $deepBody,
            attributes: ['startLine' => 12],
        );

        $malformedParam = new Param(
            var: new Error(),
            hooks: [
                new PropertyHook(
                    name: new Identifier('get'),
                    body: $deepBody,
                    attributes: ['startLine' => 24],
                ),
            ],
        );

        $traverser->traverse([$standaloneHook, $malformedParam]);

        $hotspots = $visitor->getHotspots('App\Demo', 'src/Demo.php');
        self::assertCount(2, $hotspots);
        self::assertSame('set', $hotspots[0]->methodName);
        self::assertSame(12, $hotspots[0]->line);
        self::assertSame('get', $hotspots[1]->methodName);
        self::assertSame(24, $hotspots[1]->line);
    }
}
