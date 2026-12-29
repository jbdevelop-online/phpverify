<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * One contract expression as written, with what the names in it mean.
 *
 * Callers evaluate the contracts of other declarations, so an expression keeps the scope of the place where it is written.
 */
final readonly class ContractExpressionData
{
    /**
     * @param string $text Expression in PHP syntax.
     * @param LexicalScopeData|null $scope Meaning of the names; null leaves names that are not fully qualified unresolved.
     */
    public function __construct(public string $text, public ?LexicalScopeData $scope = null) {}
}
