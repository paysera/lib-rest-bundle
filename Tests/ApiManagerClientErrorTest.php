<?php

namespace Paysera\Bundle\RestBundle\Tests;

use Exception;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\Error;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ApiManagerClientErrorTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /**
     * @var Error|null
     */
    private $renderedError;

    /**
     * @dataProvider provideClientErrors
     */
    public function testClientErrorKeepsItsStatusCode(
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

    public function provideClientErrors(): array
    {
        return [
            '406' => [
                406,
                'not_acceptable',
                'Unknown request or response format',
                new HttpException(406, 'Internal detail'),
            ],
            '409' => [
                409,
                'conflict',
                'Request conflicts with the current state of the resource',
                new ConflictHttpException('Internal detail'),
            ],
            '410' => [410, 'gone', 'Resource is no longer available', new HttpException(410, 'Internal detail')],
            '412' => [
                412,
                'precondition_failed',
                'Precondition given in the request failed',
                new HttpException(412, 'Internal detail'),
            ],
            '415' => [
                415,
                'unsupported_media_type',
                'Format of the request content is not supported',
                new HttpException(415, 'Internal detail'),
            ],
            '422' => [
                422,
                'unprocessable_entity',
                'Request content cannot be processed',
                new HttpException(422, 'Internal detail'),
            ],
            '429' => [
                429,
                'rate_limit_exceeded',
                'Too many requests',
                new TooManyRequestsHttpException(30, 'Internal detail'),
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
     * @dataProvider provideUnchangedErrors
     */
    public function testOtherHttpErrorsStayAsTheyWere(
        int $expectedStatusCode,
        string $expectedCode,
        Exception $exception
    ) {
        $response = $this->createApiManager()->getResponseForException(Request::create('/'), $exception);

        $this->assertSame($expectedStatusCode, $response->getStatusCode());
        $this->assertSame($expectedCode, $this->renderedError->getCode());
    }

    public function provideUnchangedErrors(): array
    {
        return [
            'bad request' => [400, 'invalid_request', new HttpException(400, 'Internal detail')],
            'unauthorized' => [401, 'unauthorized', new HttpException(401, 'Internal detail')],
            'forbidden' => [403, 'forbidden', new HttpException(403, 'Internal detail')],
            'not found' => [404, 'not_found', new HttpException(404, 'Internal detail')],
            'method not allowed' => [405, 'method_not_allowed', new HttpException(405, 'Internal detail')],
            'server error' => [500, 'internal_server_error', new HttpException(500, 'Internal detail')],
            'service unavailable' => [
                500,
                'internal_server_error',
                new ServiceUnavailableHttpException(30, 'Internal detail'),
            ],
            'status below 400' => [500, 'internal_server_error', new HttpException(302, 'Internal detail')],
            'status not set' => [500, 'internal_server_error', new HttpException(0, 'Internal detail')],
        ];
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
        $errorConfig->configure('invalid_request', 400, 'Request content is invalid');
        $errorConfig->configure('unauthorized', 401, 'You have not provided any credentials or they are invalid');
        $errorConfig->configure('forbidden', 403, 'You have no rights to access requested resource');
        $errorConfig->configure('not_found', 404, 'Resource was not found');
        $errorConfig->configure('internal_server_error', 500, 'Unexpected internal system error');
        $errorConfig->configure('not_acceptable', 406, 'Unknown request or response format');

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
