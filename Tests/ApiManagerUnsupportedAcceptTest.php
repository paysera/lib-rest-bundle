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
use Paysera\Component\Serializer\Encoding\Json;
use Paysera\Component\Serializer\Normalizer\ArrayNormalizer;
use Paysera\Component\Serializer\Normalizer\ViolationNormalizer;
use Paysera\Component\Serializer\Validation\PropertyPathConverterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validator\ValidatorInterface;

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
        $response = $this->getResponse(
            ['csv', 'json'],
            'application/pdf',
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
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
     */
    private function getResponse(array $responseFormats, string $accept, ApiException $exception): Response
    {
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
            new NullLogger(),
            $this->createMock(ValidatorInterface::class),
            new ErrorNormalizer($violationsNormalizer, $violationsNormalizer),
            $requestApiResolver
        );
        $apiManager->setErrorConfig($errorConfig);
        $apiManager->addEncoder(new Json(), 'json');

        $request = Request::create('/rest/v1/items');
        $request->headers->set('Accept', $accept);

        return $apiManager->getResponseForException($request, $exception);
    }
}
