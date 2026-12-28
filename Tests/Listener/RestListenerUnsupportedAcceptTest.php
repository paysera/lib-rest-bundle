<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Tests\Listener;

use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ApiException;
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
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use Paysera\Component\Serializer\Normalizer\ViolationNormalizer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class RestListenerUnsupportedAcceptTest extends TestCase
{
    private const CONTROLLER = 'items_controller::getItem';
    private const RESPONSE_MAPPER = 'items_normalizer';

    public function testResultThatCannotBeEncodedIsAnsweredWithErrorInTheFormatOfTheApi(): void
    {
        $listener = $this->createListener();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $requestType = defined(HttpKernelInterface::class . '::MAIN_REQUEST')
            ? HttpKernelInterface::MAIN_REQUEST
            : HttpKernelInterface::MASTER_REQUEST;
        $request = Request::create('/rest/v1/items');
        $request->headers->set('Accept', 'application/pdf');
        $request->attributes->set('_controller', self::CONTROLLER);

        $notAcceptable = null;
        try {
            $listener->onKernelView(new ViewEvent($kernel, $request, $requestType, ['id' => 1]));
        } catch (ApiException $exception) {
            $notAcceptable = $exception;
        }
        $this->assertNotNull($notAcceptable);

        $event = new ExceptionEvent($kernel, $request, $requestType, $notAcceptable);
        $listener->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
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

    private function createListener(): RestListener
    {
        $responseMapper = $this->createMock(NormalizerInterface::class);
        $responseMapper->method('mapFromEntity')->willReturnArgument(0);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            [self::RESPONSE_MAPPER, ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $responseMapper],
        ]);
        $api = new RestApi($container, new NullLogger());
        $api->addResponseMapper(self::RESPONSE_MAPPER, self::CONTROLLER);
        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($api, '#^/rest/#');
        $requestApiResolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $requestApiResolver->setGlobalApiUriPattern('#^/rest/#');

        $errorConfig = new ErrorConfig();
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

        return new RestListener(
            $apiManager,
            $this->createMock(ContextAwareNormalizerFactory::class),
            new NullLogger(),
            new ParameterToEntityMapBuilder(new NullLogger(), $apiManager),
            new RequestLogger(new NullLogger()),
            new ExceptionLogger(),
            $requestApiResolver,
            []
        );
    }
}
