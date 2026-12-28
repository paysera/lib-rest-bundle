<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Tests\Listener;

use Error;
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
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Component\Serializer\Encoding\Json;
use Paysera\Component\Serializer\Encoding\Plain;
use Paysera\Component\Serializer\Factory\ContextAwareNormalizerFactory;
use Paysera\Component\Serializer\Normalizer\ArrayNormalizer;
use Paysera\Component\Serializer\Normalizer\ViolationNormalizer;
use Paysera\Component\Serializer\Validation\PropertyPathConverterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Throwable;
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

    public function testPhpErrorThatTheApiCannotAnswerIsLeftToOtherListeners(): void
    {
        $error = new TypeError('Internal detail');
        $apiLogger = $this->createMock(LoggerInterface::class);
        $apiLogger->expects($this->never())->method('error');
        $apiLogger
            ->expects($this->once())
            ->method('warning')
            ->with(
                'PHP error could not be answered by the API, it is left to other listeners',
                $this->callback(function (array $context) use ($error): bool {
                    return $context['exception'] instanceof Throwable
                        && $context['exception'] !== $error
                        && !$context['exception'] instanceof ErrorException;
                })
            )
        ;
        $seenByLaterListener = false;
        $dispatcher = $this->createDispatcher($apiLogger, $seenByLaterListener, ['txt', 'json']);

        $event = $this->createEvent('/rest/v1/items', $error);
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

        $this->assertNull($event->getResponse());
        $this->assertSame($error, $event->getThrowable());
        $this->assertTrue($seenByLaterListener);
    }

    public function testPhpErrorIsLeftToOtherListenersWhenTheEncoderFailsWithAnError(): void
    {
        $error = new TypeError('Internal detail');
        $apiLogger = $this->createMock(LoggerInterface::class);
        $apiLogger->expects($this->never())->method('error');
        $apiLogger
            ->expects($this->once())
            ->method('warning')
            ->with(
                'PHP error could not be answered by the API, it is left to other listeners',
                $this->callback(function (array $context): bool {
                    return $context['exception'] instanceof Error
                        && $context['exception']->getMessage() === 'Encoder failed';
                })
            )
        ;
        $seenByLaterListener = false;
        $dispatcher = $this->createDispatcher($apiLogger, $seenByLaterListener, ['xml', 'json']);

        $event = $this->createEvent('/rest/v1/items', $error);
        $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

        $this->assertNull($event->getResponse());
        $this->assertSame($error, $event->getThrowable());
        $this->assertTrue($seenByLaterListener);
    }

    public function testFailureToAnswerAnExceptionLeavesTheListener(): void
    {
        $apiLogger = $this->createMock(LoggerInterface::class);
        $apiLogger->expects($this->never())->method('warning');
        $seenByLaterListener = false;
        $dispatcher = $this->createDispatcher($apiLogger, $seenByLaterListener, ['txt', 'json']);
        $event = $this->createEvent('/rest/v1/items', new RuntimeException('Internal detail'));

        $failure = null;
        try {
            $dispatcher->dispatch($event, KernelEvents::EXCEPTION);
        } catch (Throwable $thrown) {
            $failure = $thrown;
        }

        $this->assertNotNull($failure);
        $this->assertNotSame($event->getThrowable(), $failure);
        $this->assertNull($failure->getPrevious());
        $this->assertNull($event->getResponse());
        $this->assertFalse($seenByLaterListener);
    }

    private function createEvent(string $path, Throwable $error): ExceptionEvent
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

    /**
     * @param string[] $responseFormats
     */
    private function createDispatcher(
        LoggerInterface $apiLogger,
        bool &$seenByLaterListener,
        array $responseFormats = []
    ): EventDispatcher {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturn($this->createMock(PropertyPathConverterInterface::class));
        $registry = new RestApiRegistry();
        $api = new RestApi($container, $apiLogger);
        foreach ($responseFormats as $format) {
            $api->addResponseFormat($format);
        }
        $registry->addApiByUriPattern($api, '#^/rest/#');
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
        $apiManager->addEncoder(new Plain(), 'txt');
        $apiManager->addEncoder(new class implements EncoderInterface {
            public function encode($data)
            {
                throw new Error('Encoder failed');
            }

            public function getContentType()
            {
                return 'application/xml';
            }
        }, 'xml');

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
