<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Validator\Constraints;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

use function get_object_vars;
use function is_int;
use function is_object;
use function is_string;
use function mb_strlen;

class MinLengthUnlessUnchangedValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof MinLengthUnlessUnchanged) {
            throw new UnexpectedTypeException($constraint, MinLengthUnlessUnchanged::class);
        }

        // An empty value is NotBlank's to report.
        if (!is_string($value) || '' === $value) {
            return;
        }

        if ($this->isUnchanged($value, $constraint)) {
            return;
        }

        if (mb_strlen($value) < $constraint->min) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }

    /**
     * Compared exactly, as the Unique*Name validators compare, so the two
     * grandfathers of one DTO cannot disagree.
     */
    private function isUnchanged(string $value, MinLengthUnlessUnchanged $constraint): bool
    {
        $dto = $this->context->getObject();
        $id = is_object($dto) ? (get_object_vars($dto)['id'] ?? null) : null;
        if (!is_int($id) || $id <= 0) {
            return false;
        }

        $current = $this->entityManager->getRepository($constraint->entity)->find($id);
        if (null === $current) {
            return false;
        }

        return $this->entityManager->getClassMetadata($constraint->entity)->getFieldValue($current, $constraint->field) === $value;
    }
}
