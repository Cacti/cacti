<?php

declare(strict_types = 1);

include(__DIR__ . '/include/vendor/autoload.php');

use Rector\CodeQuality\Rector\Equal\UseIdenticalOverEqualWithSameTypeRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Foreach_\RemoveUnusedForeachKeyRector;
use Rector\DeadCode\Rector\Ternary\RemoveUselessTernaryRector;
use Rector\Php54\Rector\Array_\LongArrayToShortArrayRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector;
use Rector\TypeDeclaration\Rector\Class_\ReturnTypeFromStrictTernaryRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\Function_\AddFunctionVoidReturnTypeWhereNoReturnRector;

return RectorConfig::configure()
	->withRootFiles()
	->withPaths([
		__DIR__ . '/include',
		__DIR__ . '/lib',
		__DIR__ . '/scripts',
		__DIR__ . '/tests',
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
		AddFunctionVoidReturnTypeWhereNoReturnRector::class,
		ClosureReturnTypeRector::class,
		FunctionFirstClassCallableRector::class,
		RemoveUnusedForeachKeyRector::class,
		RemoveUselessParamTagRector::class,
		RemoveUselessReturnTagRector::class,
		RemoveUselessTernaryRector::class,
		ReturnNeverTypeRector::class,
		ReturnTypeFromStrictTernaryRector::class,
		ReturnTypeFromStrictTypedCallRector::class,
		SimplifyUselessVariableRector::class,
		UseIdenticalOverEqualWithSameTypeRector::class,
	]);
