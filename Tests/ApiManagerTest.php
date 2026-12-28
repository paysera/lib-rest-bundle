<?php

namespace Tests;

use ErrorException;
use Exception;
use Paysera\Bundle\ApiBundle\Entity\Violation as ApiBundleViolation;
use Paysera\Bundle\ApiBundle\Exception\ApiException as ApiBundleApiException;
use Paysera\Bundle\ApiBundle\Exception\NotFoundApiException as ApiBundleNotFoundApiException;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\Error;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Component\Normalization\Exception\InvalidDataException as NormalizationInvalidDataException;
use Paysera\Component\ObjectWrapper\Exception\InvalidItemException;
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Component\Serializer\Entity\Violation;
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use Paysera\Pagination\Exception\InvalidCursorException;
use Paysera\Pagination\Exception\InvalidOrderByException;
use Paysera\Pagination\Exception\TooLargeOffsetException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use TypeError;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

require_once __DIR__ . '/Fixtures/api_bundle_classes.php';
require_once __DIR__ . '/Fixtures/api_bundle_dependency_classes.php';

class ApiManagerTest extends TestCase
{
    /**
     * @var Error|null
     */
    private $renderedError;

    /**
     * @dataProvider clientErrorProvider
     */
    public function testClientErrorKeepsItsStatusCode(
        int $expectedStatusCode,
        string $expectedCode,
        string $expectedMessage,
        Exception $exception
    ): void {
        $response = $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertSame($expectedStatusCode, $response->getStatusCode());
        $this->assertSame($expectedCode, $this->renderedError->getCode());
        $this->assertSame($expectedMessage, $this->renderedError->getMessage());
    }

    /**
     * @return array<string, array{int, string, string, Exception}>
     */
    public function clientErrorProvider(): array
    {
        return [
            'not acceptable' => [
                406,
                'not_acceptable',
                'Unknown request or response format',
                new NotAcceptableHttpException('Internal detail'),
            ],
            'conflict' => [
                409,
                'conflict',
                'Request conflicts with the current state of the resource',
                new ConflictHttpException('Internal detail'),
            ],
            'gone' => [410, 'gone', 'Resource is no longer available', new GoneHttpException('Internal detail')],
            'precondition failed' => [
                412,
                'precondition_failed',
                'Precondition given in the request failed',
                new PreconditionFailedHttpException('Internal detail'),
            ],
            'unsupported media type' => [
                415,
                'unsupported_media_type',
                'Format of the request content is not supported',
                new UnsupportedMediaTypeHttpException('Internal detail'),
            ],
            'unprocessable entity' => [
                422,
                'unprocessable_entity',
                'Request content cannot be processed',
                new UnprocessableEntityHttpException('Internal detail'),
            ],
            'too many requests' => [
                429,
                'rate_limit_exceeded',
                'Too many requests',
                new TooManyRequestsHttpException(30, 'Internal detail'),
            ],
            'status given as a number' => [
                409,
                'conflict',
                'Request conflicts with the current state of the resource',
                new HttpException(409, 'Internal detail'),
            ],
            'status without a code of its own' => [
                423,
                'invalid_request',
                'Request content is invalid',
                new HttpException(423, 'Internal detail'),
            ],
            'last client error status' => [
                499,
                'invalid_request',
                'Request content is invalid',
                new HttpException(499, 'Internal detail'),
            ],
        ];
    }

    /**
     * @dataProvider unchangedErrorProvider
     */
    public function testOtherHttpErrorsStayAsTheyWere(
        int $expectedStatusCode,
        string $expectedCode,
        Exception $exception
    ): void {
        $response = $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertSame($expectedStatusCode, $response->getStatusCode());
        $this->assertSame($expectedCode, $this->renderedError->getCode());
    }

    /**
     * @return array<string, array{int, string, Exception}>
     */
    public function unchangedErrorProvider(): array
    {
        return [
            'bad request' => [400, 'invalid_request', new HttpException(400, 'Internal detail')],
            'unauthorized' => [401, 'unauthorized', new HttpException(401, 'Internal detail')],
            'forbidden' => [403, 'forbidden', new HttpException(403, 'Internal detail')],
            'not found' => [404, 'not_found', new HttpException(404, 'Internal detail')],
            'server error' => [500, 'internal_server_error', new HttpException(500, 'Internal detail')],
            'service unavailable' => [
                500,
                'internal_server_error',
                new ServiceUnavailableHttpException(30, 'Internal detail'),
            ],
            'PHP error wrapped by the listener' => [
                500,
                'internal_server_error',
                new ErrorException('Internal detail', 0, E_ERROR, __FILE__, __LINE__, new TypeError('Internal detail')),
            ],
            'status below 400' => [500, 'internal_server_error', new HttpException(302, 'Internal detail')],
            'status not set' => [500, 'internal_server_error', new HttpException(0, 'Internal detail')],
        ];
    }

    /**
     * @dataProvider wrongMethodProvider
     */
    public function testWrongMethodGetsItsOwnCodeAndStatus(string $expectedMessage, Exception $exception): void
    {
        $response = $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('method_not_allowed', $this->renderedError->getCode());
        $this->assertSame($expectedMessage, $this->renderedError->getMessage());
    }

    /**
     * @return array<string, array{string, Exception}>
     */
    public function wrongMethodProvider(): array
    {
        return [
            'status given as a number' => [
                'Used method is not allowed for this url',
                new HttpException(405, 'Internal detail'),
            ],
            'exception of the kernel' => [
                'Used method is not allowed for this url',
                new MethodNotAllowedHttpException(['GET'], 'Internal detail'),
            ],
            'exception of the router' => [
                'Provided method not allowed for this url',
                new MethodNotAllowedException(['GET'], 'Internal detail'),
            ],
        ];
    }

    public function testMethodNotAllowedWithoutStatusCodeTakesTheConfiguredOne(): void
    {
        $response = $this->createApiManager()->getResponseForException(
            new Request(),
            new ApiException(ApiException::METHOD_NOT_ALLOWED)
        );

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('method_not_allowed', $this->renderedError->getCode());
        $this->assertSame('Provided method not allowed for this url', $this->renderedError->getMessage());
    }

    public function testApiExceptionOfApiBundleKeepsItsFields(): void
    {
        $exception = new ApiBundleApiException(
            'forbidden',
            'Statement is not allowed',
            409,
            null,
            ['reason' => 'limit'],
            ['limit' => 10]
        );

        $response = $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('forbidden', $this->renderedError->getCode());
        $this->assertSame('Statement is not allowed', $this->renderedError->getMessage());
        $this->assertSame(['reason' => 'limit'], $this->renderedError->getProperties());
        $this->assertSame(['limit' => 10], $this->renderedError->getData());
        $this->assertSame([], $this->renderedError->getViolations());
    }

    public function testApiExceptionOfApiBundleWithoutStatusCodeTakesTheConfiguredOne(): void
    {
        $response = $this->createApiManager()->getResponseForException(
            new Request(),
            new ApiBundleNotFoundApiException()
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', $this->renderedError->getCode());
        $this->assertSame('Resource was not found', $this->renderedError->getMessage());
    }

    public function testApiExceptionOfApiBundleWithUnknownCodeAndNoStatusCodeIsBadRequest(): void
    {
        $response = $this->createApiManager()->getResponseForException(
            new Request(),
            new ApiBundleApiException('account_closed', 'Account is closed')
        );

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('account_closed', $this->renderedError->getCode());
        $this->assertSame('Account is closed', $this->renderedError->getMessage());
    }

    public function testViolationsOfApiBundleAreConverted(): void
    {
        $violation = (new ApiBundleViolation())
            ->setField('amount')
            ->setCode('is_blank')
            ->setMessage('This value should not be blank')
        ;
        $exception = new ApiBundleApiException(
            'invalid_parameters',
            'Some fields are invalid',
            400,
            null,
            null,
            null,
            [$violation]
        );

        $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertCount(1, $this->renderedError->getViolations());
        $converted = $this->renderedError->getViolations()[0];
        $this->assertInstanceOf(Violation::class, $converted);
        $this->assertSame('amount', $converted->getField());
        $this->assertSame('is_blank', $converted->getCode());
        $this->assertSame('This value should not be blank', $converted->getMessage());
    }

    /**
     * @dataProvider invalidInputOfApiBundleProvider
     */
    public function testInvalidInputFoundByApiBundleIsBadRequest(
        string $expectedCode,
        string $expectedMessage,
        Exception $exception
    ): void {
        $response = $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($expectedCode, $this->renderedError->getCode());
        $this->assertSame($expectedMessage, $this->renderedError->getMessage());
    }

    /**
     * @return array<string, array{string, string, Exception}>
     */
    public function invalidInputOfApiBundleProvider(): array
    {
        return [
            'invalid item of a query or body' => [
                'invalid_parameters',
                'Invalid key "limit"',
                new InvalidItemException('limit'),
            ],
            'invalid data' => [
                'invalid_parameters',
                'Expected a number',
                new NormalizationInvalidDataException('Expected a number'),
            ],
            'offset too large' => [
                'offset_too_large',
                'Given offset (2000) is bigger than maximum allowed (1000). Please use cursor-based navigation',
                new TooLargeOffsetException(1000, 2000),
            ],
            'invalid cursor' => [
                'invalid_cursor',
                'Cursor is malformed',
                new InvalidCursorException('Cursor is malformed'),
            ],
            'invalid cursor without a message' => [
                'invalid_cursor',
                'Provided cursor is invalid',
                new InvalidCursorException(),
            ],
            'unsupported order-by field' => [
                'invalid_parameters',
                'Unsupported order-by field: "name"',
                new InvalidOrderByException('name'),
            ],
        ];
    }

    private function createApiManager(): ApiManager
    {
        $api = $this->createMock(RestApi::class);
        $api->method('getAvailableResponseFormats')->willReturn(['json']);
        $requestApiResolver = $this->createMock(RequestApiResolver::class);
        $requestApiResolver->method('getApiForRequest')->willReturn($api);
        $formatDetector = $this->createMock(FormatDetector::class);
        $formatDetector->method('getResponseFormat')->willReturn('json');
        $errorNormalizer = $this->createMock(NormalizerInterface::class);
        $errorNormalizer->method('mapFromEntity')->willReturnCallback(function (Error $error): array {
            $this->renderedError = $error;

            return [];
        });
        $encoder = $this->createMock(EncoderInterface::class);
        $encoder->method('encode')->willReturn('{}');
        $encoder->method('getContentType')->willReturn('application/json');

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('invalid_request', 400, 'Request content is invalid');
        $errorConfig->configure('unauthorized', 401, 'You have not provided any credentials or they are invalid');
        $errorConfig->configure('forbidden', 403, 'You have no rights to access requested resource');
        $errorConfig->configure('not_found', 404, 'Resource was not found');
        $errorConfig->configure('internal_server_error', 500, 'Unexpected internal system error');
        $errorConfig->configure('not_acceptable', 406, 'Unknown request or response format');
        $errorConfig->configure('method_not_allowed', 405, 'Provided method not allowed for this url');

        $apiManager = new ApiManager(
            $formatDetector,
            new NullLogger(),
            $this->createMock(ValidatorInterface::class),
            $errorNormalizer,
            $requestApiResolver
        );
        $apiManager->setErrorConfig($errorConfig);
        $apiManager->addEncoder($encoder, 'json');

        return $apiManager;
    }
}
