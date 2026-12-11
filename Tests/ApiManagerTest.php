<?php

namespace Paysera\Bundle\RestBundle\Tests;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Security\SecurityStrategyInterface;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ApiManagerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /**
     * @dataProvider provideUriPatternPaths
     */
    public function testGetSecurityStrategyMatchesUriPatternAgainstThePathTheRouterMatches(
        string $pattern,
        string $path,
        bool $expectedToMatch
    ) {
        $logger = new NullLogger();
        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get');
        $securityStrategy = Mockery::mock(SecurityStrategyInterface::class);
        $restApi = new RestApi($container, $logger);
        $restApi->setSecurityStrategy($securityStrategy);

        $apiManager = new ApiManager(
            new FormatDetector($logger),
            $logger,
            Mockery::mock(ValidatorInterface::class),
            Mockery::mock(NormalizerInterface::class)
        );
        $apiManager->addApiByUriPattern($restApi, $pattern);

        $result = $apiManager->getSecurityStrategy(Request::create($path));

        $this->assertSame($expectedToMatch ? $securityStrategy : null, $result);
    }

    public function provideUriPatternPaths(): array
    {
        return [
            'plain path' => ['#^/private/#', '/private/data', true],
            'percent-encoded letter' => ['#^/private/#', '/pri%76ate/data', true],
            'percent-encoded slash' => ['#^/private/#', '/private%2Fdata', true],
            'double encoding is decoded once, as the router does' => ['#^/private/#', '/pri%2576ate/data', false],
            'other path' => ['#^/private/#', '/public/data', false],
            'encoded newline that a dot does not match in the decoded path' => ['#^/v1/.*/admin#', '/v1/x%0A/admin', true],
            'pattern written with a percent-encoded character' => ['#^/files/a%20b/#', '/files/a%20b/x', true],
        ];
    }
}
