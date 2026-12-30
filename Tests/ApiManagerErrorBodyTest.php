<?php

namespace Paysera\Bundle\RestBundle\Tests;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Bundle\RestBundle\Normalizer\ErrorNormalizer;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Component\Serializer\Encoding\Json;
use Paysera\Component\Serializer\Encoding\Plain;
use Paysera\Component\Serializer\Normalizer\ArrayNormalizer;
use Paysera\Component\Serializer\Normalizer\ViolationNormalizer;
use Paysera\Component\Serializer\Validation\PropertyPathConverterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;
use TypeError;

class ApiManagerErrorBodyTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    const NOT_FOUND = ['error' => 'not_found', 'error_description' => 'Item was not found'];
    const TRACE_ID = '0af7651916cd43dd8448eb211c80319c';

    public function testErrorIsAnsweredInTheFirstFormatOfTheApiOnUnsupportedAccept()
    {
        $response = $this->getResponse(['json', 'csv'], 'application/pdf', 'Item was not found');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(self::NOT_FOUND, json_decode($response->getContent(), true));
    }

    public function testResultThatCannotBeEncodedIsAnsweredInTheFirstFormatOfTheApi()
    {
        $request = Request::create('/rest/v1/items');
        $request->headers->set('Accept', 'application/pdf');
        $notAcceptable = null;
        try {
            (new FormatDetector(new NullLogger()))->getResponseFormat($request, ['json']);
        } catch (ApiException $exception) {
            $notAcceptable = $exception;
        }
        $this->assertNotNull($notAcceptable);

        $response = $this->createApiManager(['json'], false)->getResponseForException($request, $notAcceptable);

        $this->assertSame(406, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(
            [
                'error' => 'not_acceptable',
                'error_description' => 'API was unable to encode response in any of your supported formats',
            ],
            json_decode($response->getContent(), true)
        );
    }

    public function testSupportedAcceptIsAnsweredAsBefore()
    {
        $response = $this->getResponse(['json'], 'application/json', 'Item was not found');

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(self::NOT_FOUND, json_decode($response->getContent(), true));
    }

    public function testErrorIsPlainTextWhenTheFirstFormatHasNoEncoder()
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->never();

        $response = $this->getResponse(['csv', 'json'], 'application/pdf', 'Item was not found', [], $logger);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    public function testErrorIsPlainTextWhenTheEncoderOfTheFirstFormatGivesNoText()
    {
        $response = $this->getResponse(['txt', 'json'], 'application/pdf', 'Item was not found');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    public function testErrorIsPlainTextWhenTheFirstFormatIsAnImage()
    {
        $response = $this->getResponse(
            ['png', 'json'],
            'application/pdf',
            'Item was not found',
            ['png' => new Plain('image/png')]
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    /**
     * @dataProvider provideUnusableEncoders
     */
    public function testErrorIsPlainTextWhenTheEncoderOfTheFirstFormatGivesNoUsableAnswer(
        $encoded,
        $contentType,
        int $expectedWarnings
    ) {
        $encoder = Mockery::mock(EncoderInterface::class);
        $encoder->shouldReceive('encode')->andReturnUsing($this->returnOrThrow($encoded));
        $encoder->shouldReceive('getContentType')->andReturnUsing($this->returnOrThrow($contentType));
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->times($expectedWarnings)->with(
            'Error could not be encoded in the first format of the API, answering in plain text',
            Mockery::hasKey('exception')
        );

        $response = $this->getResponse(
            ['custom', 'json'],
            'application/pdf',
            'Item was not found',
            ['custom' => $encoder],
            $logger
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    public function provideUnusableEncoders(): array
    {
        return [
            'encoder throws an exception' => [new RuntimeException('Internal detail'), 'application/custom', 1],
            'encoder throws a PHP error' => [new TypeError('Internal detail'), 'application/custom', 1],
            'content type cannot be read' => ['CUSTOM', new RuntimeException('Internal detail'), 1],
            'encoder gives an empty text' => ['', 'application/custom', 0],
            'encoder gives no text' => [false, 'application/custom', 0],
        ];
    }

    public function testErrorIsPlainTextWhenItCannotBeEncodedInTheFirstFormat()
    {
        $response = $this->getResponse(['json'], 'application/pdf', "Item \xB1 was not found");

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame("Item \xB1 was not found", $response->getContent());
    }

    /**
     * @dataProvider provideTraceIds
     */
    public function testErrorHasTraceIdOfTheRequestWhenEnabled($header, $expectedTraceId)
    {
        $expected = $expectedTraceId === null ? self::NOT_FOUND : self::NOT_FOUND + ['trace_id' => $expectedTraceId];

        $this->assertSame($expected, $this->getErrorBody(true, $header));
    }

    public function provideTraceIds(): array
    {
        return [
            'identifier of the gateway' => [self::TRACE_ID, self::TRACE_ID],
            'all allowed characters' => ['Az09._-', 'Az09._-'],
            '200 characters' => [str_repeat('a', 200), str_repeat('a', 200)],
            'no header' => [null, null],
            'empty' => ['', null],
            '201 characters' => [str_repeat('a', 201), null],
            'space' => ['abc def', null],
            'markup' => ['<script>', null],
            'quote' => ['abc"def', null],
            'new line at the end' => ["abc\n", null],
            'not ASCII' => ['abcž', null],
        ];
    }

    public function testErrorHasNoTraceIdByDefault()
    {
        $this->assertSame(self::NOT_FOUND, $this->getErrorBody(false, self::TRACE_ID));
    }

    private function getErrorBody(bool $traceIdEnabled, $traceIdHeader): array
    {
        $request = Request::create('/rest/v1/items');
        if ($traceIdHeader !== null) {
            $request->headers->set('Paysera-Trace-Id', $traceIdHeader);
        }
        $response = $this->createApiManager(['json'], $traceIdEnabled)->getResponseForException(
            $request,
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
        );

        return json_decode($response->getContent(), true);
    }

    private function getResponse(
        array $responseFormats,
        string $accept,
        string $message,
        array $encoders = [],
        LoggerInterface $logger = null
    ) {
        $request = Request::create('/rest/v1/items');
        $request->headers->set('Accept', $accept);

        return $this->createApiManager($responseFormats, false, $encoders, $logger)->getResponseForException(
            $request,
            new ApiException(ApiException::NOT_FOUND, $message)
        );
    }

    private function returnOrThrow($value): callable
    {
        return function () use ($value) {
            if ($value instanceof Throwable) {
                throw $value;
            }

            return $value;
        };
    }

    private function createApiManager(
        array $responseFormats,
        bool $traceIdEnabled,
        array $encoders = [],
        LoggerInterface $logger = null
    ): ApiManager {
        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')->andReturn(Mockery::mock(PropertyPathConverterInterface::class));
        $api = new RestApi($container, new NullLogger());
        foreach ($responseFormats as $format) {
            $api->addResponseFormat($format);
        }

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('not_found', 404, 'Resource was not found');
        $errorConfig->configure('not_acceptable', 406, 'Unknown request or response format');
        $violationsNormalizer = new ArrayNormalizer(new ViolationNormalizer());
        $apiManager = new ApiManager(
            new FormatDetector(new NullLogger()),
            $logger !== null ? $logger : new NullLogger(),
            Mockery::mock(ValidatorInterface::class),
            new ErrorNormalizer($violationsNormalizer, $violationsNormalizer)
        );
        $apiManager->setErrorConfig($errorConfig);
        $apiManager->addEncoder(new Json(), 'json');
        $apiManager->addEncoder(new Plain(), 'txt');
        foreach ($encoders as $format => $encoder) {
            $apiManager->addEncoder($encoder, $format);
        }
        $apiManager->addApiByUriPattern($api, '#^/rest/#');
        if ($traceIdEnabled) {
            $apiManager->setErrorTraceIdEnabled(true);
        }

        return $apiManager;
    }
}
