<?php

/**
 * Copies of the classes of paysera/lib-api-bundle that ApiManager reads.
 * The package is not installed with this bundle, so the tests declare the classes when they are missing.
 */

namespace Paysera\Bundle\ApiBundle\Exception {
    use Exception;

    if (!class_exists(ApiException::class)) {
        class ApiException extends Exception
        {
            private $errorCode;
            private $statusCode;
            private $properties;
            private $data;
            private $violations;

            public function __construct(
                $errorCode,
                $message = null,
                $statusCode = null,
                ?Exception $previous = null,
                $properties = null,
                $data = null,
                array $violations = []
            ) {
                parent::__construct($message ?: '', 0, $previous);

                $this->errorCode = $errorCode;
                $this->statusCode = $statusCode;
                $this->properties = $properties;
                $this->data = $data;
                $this->violations = $violations;
            }

            public function getErrorCode()
            {
                return $this->errorCode;
            }

            public function getStatusCode()
            {
                return $this->statusCode;
            }

            public function getProperties()
            {
                return $this->properties;
            }

            public function getData()
            {
                return $this->data;
            }

            public function getViolations()
            {
                return $this->violations;
            }
        }
    }

    if (!class_exists(NotFoundApiException::class)) {
        class NotFoundApiException extends ApiException
        {
            public function __construct($message = null, $statusCode = null, $previous = null)
            {
                parent::__construct('not_found', $message, $statusCode, $previous);
            }
        }
    }
}

namespace Paysera\Bundle\ApiBundle\Entity {
    if (!class_exists(Violation::class)) {
        class Violation
        {
            private $field;
            private $code;
            private $message;

            public function getField()
            {
                return $this->field;
            }

            public function setField($field)
            {
                $this->field = $field;

                return $this;
            }

            public function getCode()
            {
                return $this->code;
            }

            public function setCode($code)
            {
                $this->code = $code;

                return $this;
            }

            public function getMessage()
            {
                return $this->message;
            }

            public function setMessage($message)
            {
                $this->message = $message;

                return $this;
            }
        }
    }
}
