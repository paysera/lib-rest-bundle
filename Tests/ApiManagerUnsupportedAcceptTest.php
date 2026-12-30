<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Tests;

use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Bundle\RestBundle\Normalizer\ErrorNormalizer;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Bundle\RestBundle\Service\RequestApiKeyResolver;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Bundle\RestBundle\Service\RestApiRegistry;
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Component\Serializer\Encoding\Json;
use Paysera\Component\Serializer\Encoding\Plain;
use Paysera\Component\Serializer\Normalizer\ArrayNormalizer;
use Paysera\Component\Serializer\Normalizer\ViolationNormalizer;
use Paysera\Component\Serializer\Validation\PropertyPathConverterInterface;
use PHPUnit\Framework\MockObject\Stub\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;
use TypeError;

class ApiManagerUnsupportedAcceptTest extends TestCase
{
    public function testErrorIsAnsweredInTheFirstFormatOfTheApi(): void
    {
        $response = $this->getResponse(
            ['json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(
            ['error' => 'not_found', 'error_description' => 'Item was not found'],
            json_decode($response->getContent(), true)
        );
    }

    public function testResultThatCannotBeEncodedIsAnsweredInTheFirstFormatOfTheApi(): void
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

        $response = $this->getResponse(['json'], 'application/pdf', $notAcceptable);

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

    public function testSupportedAcceptIsAnsweredAsBefore(): void
    {
        $response = $this->getResponse(
            ['json'],
            'application/json',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
        );

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(
            ['error' => 'not_found', 'error_description' => 'Item was not found'],
            json_decode($response->getContent(), true)
        );
    }

    public function testErrorIsPlainTextWhenTheFirstFormatHasNoEncoder(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $response = $this->getResponse(
            ['csv', 'json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found'),
            [],
            $logger
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    public function testErrorIsPlainTextWhenItCannotBeEncodedInTheFirstFormat(): void
    {
        $response = $this->getResponse(
            ['json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, "Item \xB1 was not found")
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame("Item \xB1 was not found", $response->getContent());
    }

    public function testErrorIsPlainTextWhenTheEncoderOfTheFirstFormatGivesNoText(): void
    {
        $response = $this->getResponse(
            ['txt', 'json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    public function testErrorIsPlainTextWhenTheFirstFormatIsAnImage(): void
    {
        $response = $this->getResponse(
            ['png', 'json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found'),
            ['png' => new Plain('image/png')]
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    /**
     * @dataProvider unusableEncoderProvider
     *
     * @param mixed $encoded
     * @param mixed $contentType
     */
    public function testErrorIsPlainTextWhenTheEncoderOfTheFirstFormatGivesNoUsableAnswer(
        $encoded,
        $contentType,
        int $expectedWarnings
    ): void {
        $encoder = $this->createMock(EncoderInterface::class);
        $encoder->method('encode')->will($this->returnOrThrow($encoded));
        $encoder->method('getContentType')->will($this->returnOrThrow($contentType));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly($expectedWarnings))->method('warning')->with(
            'Error could not be encoded in the first format of the API, answering in plain text',
            $this->arrayHasKey('exception')
        );

        $response = $this->getResponse(
            ['custom', 'json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found'),
            ['custom' => $encoder],
            $logger
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('Item was not found', $response->getContent());
    }

    /**
     * @return array<string, array{mixed, mixed, int}>
     */
    public function unusableEncoderProvider(): array
    {
        return [
            'encoder throws an exception' => [new RuntimeException('Internal detail'), 'application/custom', 1],
            'encoder throws a PHP error' => [new TypeError('Internal detail'), 'application/custom', 1],
            'content type cannot be read' => ['CUSTOM', new RuntimeException('Internal detail'), 1],
            'encoder gives an empty text' => ['', 'application/custom', 0],
            'encoder gives no text' => [false, 'application/custom', 0],
        ];
    }

    public function testFirstFormatIsUsedWhenTheApiHasSeveral(): void
    {
        $response = $this->getResponse(
            ['json', 'csv'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
    }

    /**
     * @param string[] $responseFormats
     * @param array<string, EncoderInterface> $encoders
     */
    private function getResponse(
        array $responseFormats,
        string $accept,
        ApiException $exception,
        array $encoders = [],
        ?LoggerInterface $logger = null
    ): Response {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($this->createMock(PropertyPathConverterInterface::class));
        $api = new RestApi($container, new NullLogger());
        foreach ($responseFormats as $format) {
            $api->addResponseFormat($format);
        }
        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($api, '#^/rest/#');
        $requestApiResolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $requestApiResolver->setGlobalApiUriPattern('#^/rest/#');

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('not_found', 404, 'Resource was not found');
        $errorConfig->configure('not_acceptable', 406, 'Unknown request or response format');
        $violationsNormalizer = new ArrayNormalizer(new ViolationNormalizer());
        $apiManager = new ApiManager(
            new FormatDetector(new NullLogger()),
            $logger ?? new NullLogger(),
            $this->createMock(ValidatorInterface::class),
            new ErrorNormalizer($violationsNormalizer, $violationsNormalizer),
            $requestApiResolver
        );
        $apiManager->setErrorConfig($errorConfig);
        $apiManager->addEncoder(new Json(), 'json');
        $apiManager->addEncoder(new Plain(), 'txt');
        foreach ($encoders as $format => $encoder) {
            $apiManager->addEncoder($encoder, $format);
        }

        $request = Request::create('/rest/v1/items');
        $request->headers->set('Accept', $accept);

        return $apiManager->getResponseForException($request, $exception);
    }

    /**
     * @param mixed $value
     */
    private function returnOrThrow($value): Stub
    {
        return $value instanceof Throwable ? $this->throwException($value) : $this->returnValue($value);
    }
}
