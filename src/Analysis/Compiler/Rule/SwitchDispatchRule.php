<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PHPVerify\Analysis\Compiler\Node\SwitchDispatchNode;
use PHPVerify\Analysis\Data\DecisionData;
use PHPVerify\Analysis\Data\OutcomeData;

/**
 * Compiles the choice of a switch statement's first executed case, comparing with `==`.
 */
class SwitchDispatchRule extends AbstractSelectionRule
{
    /**
     * Accepts the dispatch of switch statements.
     *
     * @param Expr $node Expression node.
     * @return bool True for SwitchDispatchNode.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof SwitchDispatchNode;
    }

    /** @inheritDoc */
    public function decision(Expr $node): DecisionData
    {
        assert($node instanceof SwitchDispatchNode);
        $choices = [];
        $fallback = count($node->cases);
        foreach ($node->cases as $position => $condition) {
            if ($condition === null) {
                $fallback = $position;
            } else {
                $choices[] = [$condition, new OutcomeData(new Scalar\Int_($position))];
            }
        }

        return $this->selection($node->cond, $choices, new OutcomeData(new Scalar\Int_($fallback)));
    }

    /**
     * PHP converts each case of `switch (true)` and `switch (false)` to a Boolean, while `==` compares by truth without converting.
     *
     * @inheritDoc
     */
    protected function comparison(Expr $subject, Expr $condition): Expr
    {
        $isTest = $subject instanceof Expr\ConstFetch && in_array($subject->name->toLowerString(), ['true', 'false'], true);

        return new BinaryOp\Equal($subject, $isTest ? new Expr\Cast\Bool_($condition, $condition->getAttributes()) : $condition);
    }
}
