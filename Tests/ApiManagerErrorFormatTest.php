<?php

namespace Paysera\Bundle\RestBundle\Tests;

use Exception;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Paysera\Bundle\ApiBundle\Entity\Violation as ApiBundleViolation;
use Paysera\Bundle\ApiBundle\Exception\ApiException as ApiBundleApiException;
use Paysera\Bundle\ApiBundle\Exception\NotFoundApiException as ApiBundleNotFoundApiException;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\Error;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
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
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

require_once __DIR__ . '/Fixtures/api_bundle_classes.php';
require_once __DIR__ . '/Fixtures/api_bundle_dependency_classes.php';

class ApiManagerErrorFormatTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    const UNAUTHORIZED_MESSAGE = 'You have not provided any credentials or they are invalid';

    /**
     * @var Error|null
     */
    private $renderedError;

    /**
     * @dataProvider provideErrors
     */
    public function testExceptionGetsItsAnswer(
        int $expectedStatusCode,
        string $expectedCode,
        string $expectedMessage,
        Exception $exception
    ) {
        $response = $this->createApiManager()->getResponseForException(Request::create('/'), $exception);

        $this->assertSame($expectedStatusCode, $response->getStatusCode());
        $this->assertSame($expectedCode, $this->renderedError->getCode());
        $this->assertSame($expectedMessage, $this->renderedError->getMessage());
    }

    public function provideErrors(): array
    {
        $wrongSignature = new AuthenticationException('Invalid mac value', 999);
        $timestamp = new AuthenticationException('Timestamp is too old; server time is 1798450000', 999);

        return [
            'HTTP 405 has its own code' => [
                405,
                'method_not_allowed',
                'Used method is not allowed for this url',
                new MethodNotAllowedHttpException(['GET'], 'Internal detail'),
            ],
            'HTTP 405 given as a number has its own code' => [
                405,
                'method_not_allowed',
                'Used method is not allowed for this url',
                new HttpException(405, 'Internal detail'),
            ],
            'HTTP 404 stays not_found' => [
                404,
                'not_found',
                'Used method is not allowed for this url',
                new HttpException(404, 'Internal detail'),
            ],
            'routing wrong method has its own code and status' => [
                405,
                'method_not_allowed',
                'Provided method not allowed for this url',
                new MethodNotAllowedException(['GET']),
            ],
            'method_not_allowed without a status code takes the configured one' => [
                405,
                'method_not_allowed',
                'Provided method not allowed for this url',
                new ApiException(ApiException::METHOD_NOT_ALLOWED, ''),
            ],
            'ApiException of lib-api-bundle keeps its fields' => [
                409,
                'forbidden',
                'Statement is not allowed',
                new ApiBundleApiException('forbidden', 'Statement is not allowed', 409),
            ],
            'ApiException of lib-api-bundle without a status code takes the configured one' => [
                404,
                'not_found',
                'Resource was not found',
                new ApiBundleNotFoundApiException(),
            ],
            'ApiException of lib-api-bundle with an unknown code and no status code' => [
                400,
                'account_closed',
                'Account is closed',
                new ApiBundleApiException('account_closed', 'Account is closed'),
            ],
            'invalid item of a query or body' => [
                400,
                'invalid_parameters',
                'Invalid key "limit"',
                new InvalidItemException('limit'),
            ],
            'invalid data' => [
                400,
                'invalid_parameters',
                'Expected a number',
                new NormalizationInvalidDataException('Expected a number'),
            ],
            'offset too large' => [
                400,
                'offset_too_large',
                'Given offset (2000) is bigger than maximum allowed (1000). Please use cursor-based navigation',
                new TooLargeOffsetException(1000, 2000),
            ],
            'invalid cursor' => [
                400,
                'invalid_cursor',
                'Cursor is malformed',
                new InvalidCursorException('Cursor is malformed'),
            ],
            'invalid cursor without a message' => [
                400,
                'invalid_cursor',
                'Provided cursor is invalid',
                new InvalidCursorException(),
            ],
            'unsupported order-by field' => [
                400,
                'invalid_parameters',
                'Unsupported order-by field: "name"',
                new InvalidOrderByException('name'),
            ],
            'client without rights' => [
                403,
                'forbidden',
                'Access Denied.',
                new AccessDeniedException('Access Denied.'),
            ],
            'wrong signature: message of code 999 is shown' => [
                401,
                'unauthorized',
                'Invalid mac value',
                $wrongSignature,
            ],
            'timestamp out of range: message of code 999 is shown' => [
                401,
                'unauthorized',
                'Timestamp is too old; server time is 1798450000',
                $timestamp,
            ],
            'timestamp out of range, converted by the MAC bundle to an ApiException' => [
                401,
                'invalid_timestamp',
                'Timestamp is too old; server time is 1798450000',
                new ApiException('invalid_timestamp', 'Timestamp is too old; server time is 1798450000', 401),
            ],
            'failed authentication with another code, such as an unknown MAC id' => [
                401,
                'unauthorized',
                self::UNAUTHORIZED_MESSAGE,
                new AuthenticationException('Internal detail'),
            ],
            'no token found by the authorization checker' => [
                401,
                'unauthorized',
                'No authorization data found',
                new AuthenticationCredentialsNotFoundException('Internal detail'),
            ],
            'access denied by the application' => [
                403,
                'forbidden',
                'Not from this network',
                new AccessDeniedHttpException('Not from this network'),
            ],
            'unexpected error' => [
                500,
                'internal_server_error',
                'Unexpected internal system error',
                new RuntimeException('Internal detail'),
            ],
        ];
    }

    public function testApiExceptionOfApiBundleKeepsItsOtherFields()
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
            ['reason' => 'limit'],
            ['limit' => 10],
            [$violation]
        );

        $this->createApiManager()->getResponseForException(Request::create('/'), $exception);

        $this->assertSame(['reason' => 'limit'], $this->renderedError->getProperties());
        $this->assertSame(['limit' => 10], $this->renderedError->getData());
        $this->assertCount(1, $this->renderedError->getViolations());
        $converted = $this->renderedError->getViolations()[0];
        $this->assertInstanceOf(Violation::class, $converted);
        $this->assertSame('amount', $converted->getField());
        $this->assertSame('is_blank', $converted->getCode());
        $this->assertSame('This value should not be blank', $converted->getMessage());
    }

    private function createApiManager(): ApiManager
    {
        $encoder = Mockery::mock(EncoderInterface::class);
        $encoder->shouldReceive('encode')->andReturn('{}');
        $encoder->shouldReceive('getContentType')->andReturn('application/json');

        $api = Mockery::mock(RestApi::class);
        $api->shouldReceive('getAvailableResponseFormats')->andReturn(['json']);
        $api->shouldReceive('getEncoder')->andReturn($encoder);
        $api->shouldReceive('getErrorConfig')->andReturn(null);

        $formatDetector = Mockery::mock(FormatDetector::class);
        $formatDetector->shouldReceive('getResponseFormat')->andReturn('json');

        $errorNormalizer = Mockery::mock(NormalizerInterface::class);
        $errorNormalizer->shouldReceive('mapFromEntity')->andReturnUsing(function (Error $error) {
            $this->renderedError = $error;

            return [];
        });

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('unauthorized', 401, self::UNAUTHORIZED_MESSAGE);
        $errorConfig->configure('forbidden', 403, 'You have no rights to access requested resource');
        $errorConfig->configure('not_found', 404, 'Resource was not found');
        $errorConfig->configure('internal_server_error', 500, 'Unexpected internal system error');
        $errorConfig->configure('method_not_allowed', 405, 'Provided method not allowed for this url');

        $apiManager = new ApiManager(
            $formatDetector,
            new NullLogger(),
            Mockery::mock(ValidatorInterface::class),
            $errorNormalizer
        );
        $apiManager->setErrorConfig($errorConfig);
        $apiManager->addApiByUriPattern($api, '#^/#');

        return $apiManager;
    }
}
