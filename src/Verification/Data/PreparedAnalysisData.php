<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\SignatureReader;
use PHPVerify\Verification\ContractCallResolver;

/**
 * What is known of an analysis before the first statement of its body is explored.
 */
final readonly class PreparedAnalysisData
{
    /**
     * @param SignatureReader $signatures Reads signatures with the classes of the source.
     * @param SignatureData $signature Parameters, `this` included for instance methods.
     * @param ContractsData $contracts Contracts of the function.
     * @param HeapData|null $entry Object state at entry; null where none is modelled.
     * @param ContractCallResolver|null $calls Contracts of callees; null without a scope.
     * @param string $precondition Boolean SMT condition of typed inputs that satisfy the preconditions.
     */
    public function __construct(
        public SignatureReader $signatures,
        public SignatureData $signature,
        public ContractsData $contracts,
        public ?HeapData $entry,
        public ?ContractCallResolver $calls,
        public string $precondition,
    ) {}
}
