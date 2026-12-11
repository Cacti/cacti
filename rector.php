<?php

declare(strict_types = 1);

include(__DIR__ . '/include/vendor/autoload.php');

use Rector\CodeQuality\Rector\Equal\UseIdenticalOverEqualWithSameTypeRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveDoubleAssignRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\Closure\RemoveUnusedClosureVariableUseRector;
use Rector\DeadCode\Rector\Concat\RemoveConcatAutocastRector;
use Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector;
use Rector\DeadCode\Rector\If_\RemoveOverriddenAssignBeforeIfElseRector;
use Rector\DeadCode\Rector\Return_\RemoveDeadConditionAboveReturnRector;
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
		RecastingRemovalRector::class,
		RemoveConcatAutocastRector::class,
		RemoveDeadConditionAboveReturnRector::class,
		RemoveDoubleAssignRector::class,
		RemoveOverriddenAssignBeforeIfElseRector::class,
		RemoveUnusedClosureVariableUseRector::class,
		RemoveUnusedForeachKeyRector::class,
		RemoveUselessParamTagRector::class,
		RemoveUselessReturnTagRector::class,
		RemoveUselessTernaryRector::class,
		SimplifyUselessVariableRector::class,
		UseIdenticalOverEqualWithSameTypeRector::class,
	]);
