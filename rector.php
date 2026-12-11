<?php

declare(strict_types = 1);

include(__DIR__ . '/include/vendor/autoload.php');

use Rector\CodeQuality\Rector\Equal\UseIdenticalOverEqualWithSameTypeRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\CodeQuality\Rector\Ternary\UnnecessaryTernaryExpressionRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector;
use Rector\DeadCode\Rector\Ternary\RemoveUselessTernaryRector;
use Rector\Php54\Rector\Array_\LongArrayToShortArrayRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;

return RectorConfig::configure()
	->withRootFiles()
	->withPaths([
		__DIR__ . '/include',
		__DIR__ . '/lib',
		__DIR__ . '/scripts',
	])
	->withSkip([
		__DIR__ . '/include/vendor',
		__DIR__ . '/myadmin*',
		LongArrayToShortArrayRector::class
	])
	->withPhpSets()
	->withTypeCoverageLevel(0)
	->withDeadCodeLevel(0)
	->withCodeQualityLevel(0)
	->withRules([
		AddArrowFunctionReturnTypeRector::class,
		AddClosureNeverReturnTypeRector::class,
		ClosureReturnTypeRector::class,
		FunctionFirstClassCallableRector::class,
		RemoveUnusedForeachKeyRector::class,
		RemoveUselessParamTagRector::class,
		RemoveUselessReturnTagRector::class,
		RemoveUselessTernaryRector::class,
		SimplifyBoolIdenticalTrueRector::class,
		SimplifyUselessVariableRector::class,
		UnnecessaryTernaryExpressionRector::class,
		UseIdenticalOverEqualWithSameTypeRector::class,
	]);
