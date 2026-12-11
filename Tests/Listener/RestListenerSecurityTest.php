<?php

namespace Paysera\Bundle\RestBundle\Tests\Listener;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Bundle\RestBundle\Listener\RestListener;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Security\SecurityStrategyInterface;
use Paysera\Bundle\RestBundle\Service\ExceptionLogger;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Bundle\RestBundle\Service\ParameterToEntityMapBuilder;
use Paysera\Bundle\RestBundle\Service\RequestApiKeyResolver;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Bundle\RestBundle\Service\RequestLogger;
use Paysera\Bundle\RestBundle\Service\RestApiRegistry;
use Paysera\Component\Serializer\Factory\ContextAwareNormalizerFactory;
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class RestListenerSecurityTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /**
     * @dataProvider providePathsOfTheUriPatternApi
     */
    public function testOnKernelControllerChecksTheSecurityStrategyOfTheApiMatchedByUriPattern(string $path)
    {
        $request = Request::create($path);
        $request->attributes->set('_controller', 'App\\Controller\\PrivateController::getDataAction');

        $securityStrategy = Mockery::mock(SecurityStrategyInterface::class);
        $securityStrategy->shouldReceive('isAllowed')->once()->with($request)->andReturn(false);

        $event = Mockery::mock(KernelEvent::class);
        $event->shouldReceive('getRequest')->andReturn($request);

        try {
            $this->createRestListener($securityStrategy)->onKernelController($event);
            $this->fail('Expected the security strategy to forbid the request');
        } catch (ApiException $exception) {
            $this->assertSame(ApiException::FORBIDDEN, $exception->getErrorCode());
        }
    }

    public function providePathsOfTheUriPatternApi(): array
    {
        return [
            'plain path' => ['/private/data'],
            'percent-encoded letter' => ['/pri%76ate/data'],
            'percent-encoded slash' => ['/private%2Fdata'],
        ];
    }

    private function createRestListener(SecurityStrategyInterface $securityStrategy): RestListener
    {
        $logger = new NullLogger();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get');
        $restApi = new RestApi($container, $logger);
        $restApi->setSecurityStrategy($securityStrategy);

        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($restApi, '#^/private/#');
        $requestApiResolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $requestApiResolver->setGlobalApiUriPattern('#(^/private/)#');

        $apiManager = new ApiManager(
            new FormatDetector($logger),
            $logger,
            Mockery::mock(ValidatorInterface::class),
            Mockery::mock(NormalizerInterface::class),
            $requestApiResolver
        );

        $requestLogger = Mockery::mock(RequestLogger::class);
        $requestLogger->shouldReceive('log');

        return new RestListener(
            $apiManager,
            Mockery::mock(ContextAwareNormalizerFactory::class),
            $logger,
            Mockery::mock(ParameterToEntityMapBuilder::class),
            $requestLogger,
            Mockery::mock(ExceptionLogger::class),
            $requestApiResolver,
            []
        );
    }
}
