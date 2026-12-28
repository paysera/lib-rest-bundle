<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Tests\Listener;

use ErrorException;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Listener\RestListener;
use Paysera\Bundle\RestBundle\Normalizer\ErrorNormalizer;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\ExceptionLogger;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Bundle\RestBundle\Service\ParameterToEntityMapBuilder;
use Paysera\Bundle\RestBundle\Service\RequestApiKeyResolver;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Bundle\RestBundle\Service\RequestLogger;
use Paysera\Bundle\RestBundle\Service\RestApiRegistry;
use Paysera\Component\Serializer\Encoding\Json;
use Paysera\Component\Serializer\Factory\ContextAwareNormalizerFactory;
use Paysera\Component\Serializer\Normalizer\ArrayNormalizer;
use Paysera\Component\Serializer\Normalizer\ViolationNormalizer;
use Paysera\Component\Serializer\Validation\PropertyPathConverterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use TypeError;

class RestListenerPhpErrorTest extends TestCase
{
    public function testPhpErrorInRestApiGetsErrorResponseOfTheApi(): void
    {
        $error = new TypeError('Internal detail');
        $apiLogger = $this->createMock(LoggerInterface::class);
        $apiLogger
            ->expects($this->once())
            ->method('error')
            ->with('Internal detail', $this->callback(function (array $context) use ($error): bool {
                return $context['exception'] instanceof ErrorException
                    && $context['exception']->getPrevious() === $error;
            }))
        ;
        $seenByLaterListener = false;
        $dispatcher = $this->createDispatcher($apiLogger, $seenByLaterListener);

        $event = $this->createEvent('/rest/v1/items', $error);
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(
            ['error' => 'internal_server_error', 'error_description' => 'Unexpected internal system error'],
            json_decode($response->getContent(), true)
        );
        $this->assertSame($error, $event->getThrowable());
        $this->assertFalse($seenByLaterListener);
    }

    public function testPhpErrorOutsideRestApiIsLeftToOtherListeners(): void
    {
        $apiLogger = $this->createMock(LoggerInterface::class);
        $apiLogger->expects($this->never())->method('error');
        $seenByLaterListener = false;
        $dispatcher = $this->createDispatcher($apiLogger, $seenByLaterListener);

        $event = $this->createEvent('/other', new TypeError('Internal detail'));
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

        $this->assertNull($event->getResponse());
        $this->assertTrue($seenByLaterListener);
    }

    private function createEvent(string $path, TypeError $error): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create($path),
            defined(HttpKernelInterface::class . '::MAIN_REQUEST')
                ? HttpKernelInterface::MAIN_REQUEST
                : HttpKernelInterface::MASTER_REQUEST,
            $error
        );
    }

    private function createDispatcher(LoggerInterface $apiLogger, bool &$seenByLaterListener): EventDispatcher
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($this->createMock(PropertyPathConverterInterface::class));
        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern(new RestApi($container, $apiLogger), '#^/rest/#');
        $requestApiResolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $requestApiResolver->setGlobalApiUriPattern('#^/rest/#');

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('internal_server_error', 500, 'Unexpected internal system error');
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

        $restListener = new RestListener(
            $apiManager,
            $this->createMock(ContextAwareNormalizerFactory::class),
            new NullLogger(),
            new ParameterToEntityMapBuilder(new NullLogger(), $apiManager),
            new RequestLogger(new NullLogger()),
            new ExceptionLogger(),
            $requestApiResolver,
            []
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::EXCEPTION, [$restListener, 'onKernelException'], 10);
        $dispatcher->addListener(KernelEvents::EXCEPTION, function () use (&$seenByLaterListener): void {
            $seenByLaterListener = true;
        }, 0);

        return $dispatcher;
    }
}
