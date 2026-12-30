<?php

/**
 * Copies of the exceptions of the packages paysera/lib-api-bundle works with: paysera/lib-object-wrapper,
 * paysera/lib-normalization and paysera/lib-pagination.
 * They are not installed with this bundle, so the tests declare the classes when they are missing.
 */

namespace Paysera\Component\ObjectWrapper\Exception {
    use Exception;

    if (!class_exists(InvalidItemException::class)) {
        class InvalidItemException extends Exception
        {
            public function __construct($key, $message = null, Exception $previous = null)
            {
                parent::__construct($message !== null ? $message : sprintf('Invalid key "%s"', $key), 0, $previous);
            }
        }
    }
}

namespace Paysera\Component\Normalization\Exception {
    use RuntimeException;

    if (!class_exists(InvalidDataException::class)) {
        class InvalidDataException extends RuntimeException
        {
        }
    }
}

namespace Paysera\Pagination\Exception {
    use RuntimeException;

    if (!class_exists(PaginationException::class)) {
        class PaginationException extends RuntimeException
        {
        }
    }

    if (!class_exists(TooLargeOffsetException::class)) {
        class TooLargeOffsetException extends PaginationException
        {
            public function __construct(int $maximumOffset, int $givenOffset)
            {
                parent::__construct(sprintf(
                    'Given offset (%s) is bigger than maximum allowed (%s). Please use cursor-based navigation',
                    $givenOffset,
                    $maximumOffset
                ));
            }
        }
    }

    if (!class_exists(InvalidCursorException::class)) {
        class InvalidCursorException extends PaginationException
        {
        }
    }

    if (!class_exists(InvalidOrderByException::class)) {
        class InvalidOrderByException extends PaginationException
        {
            public function __construct(string $orderBy)
            {
                parent::__construct(sprintf('Unsupported order-by field: "%s"', $orderBy));
            }
        }
    }
}
