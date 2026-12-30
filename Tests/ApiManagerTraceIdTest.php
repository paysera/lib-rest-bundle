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
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ApiManagerTraceIdTest extends TestCase
{
    private const ERROR = ['error' => 'not_found', 'error_description' => 'Item was not found'];

    /**
     * @dataProvider traceIdProvider
     */
    public function testErrorHasTraceIdOfTheRequestWhenEnabled(?string $header, ?string $expectedTraceId): void
    {
        $expected = $expectedTraceId === null ? self::ERROR : self::ERROR + ['trace_id' => $expectedTraceId];

        $this->assertSame($expected, $this->getErrorBody(true, $header));
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public function traceIdProvider(): array
    {
        return [
            'identifier of the gateway' => ['0af7651916cd43dd8448eb211c80319c', '0af7651916cd43dd8448eb211c80319c'],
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

    public function testErrorHasNoTraceIdByDefault(): void
    {
        $this->assertSame(self::ERROR, $this->getErrorBody(false, '0af7651916cd43dd8448eb211c80319c'));
    }

    /**
     * @return array<string, mixed>
     */
    private function getErrorBody(bool $enabled, ?string $header): array
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($this->createMock(PropertyPathConverterInterface::class));
        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern(new RestApi($container, new NullLogger()), '#^/rest/#');
        $requestApiResolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $requestApiResolver->setGlobalApiUriPattern('#^/rest/#');

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('not_found', 404, 'Resource was not found');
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
        if ($enabled) {
            $apiManager->setErrorTraceIdEnabled(true);
        }

        $request = Request::create('/rest/v1/items');
        if ($header !== null) {
            $request->headers->set('Paysera-Trace-Id', $header);
        }
        $response = $apiManager->getResponseForException(
            $request,
            new ApiException(ApiException::NOT_FOUND, 'Item was not found')
        );

        return json_decode($response->getContent(), true);
    }
}
