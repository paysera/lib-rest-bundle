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
    public function testGetSecurityStrategyOfASingleUriPattern(
        string $pattern,
        string $path,
        bool $expectedToMatch
    ) {
        $securityStrategy = Mockery::mock(SecurityStrategyInterface::class);
        $apiManager = $this->createApiManager([$pattern => $securityStrategy]);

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
            'encoded newline together with an encoded letter' => ['#^/v1/.*/admin#', '/v1/x%0A/adm%69n', true],
            'lowercase encoded newline together with an encoded slash' => ['#^/v1/.*/admin#', '/v1/x%0a%2Fadmin', true],
            'encoded newline at the end of the path' => ['#^/private/\d+$#', '/private/7%0A', true],
            'encoded newline after a number at the end of the path' => ['#^/items/\d+$#', '/items/5%0A', true],
            'pattern written with a percent-encoded character' => ['#^/files/a%20b/#', '/files/a%20b/x', true],
            'utf-8 pattern and a raw path it matches' => ['#^/private/#u', '/private/%FF', true],
            'utf-8 pattern and a path that is invalid utf-8 once decoded' => ['#^/private/#u', '/pri%76ate/%FF', false],
        ];
    }

    /**
     * @dataProvider providePathsOfOverlappingUriPatterns
     */
    public function testGetSecurityStrategyOfOverlappingUriPatterns(
        string $firstPattern,
        string $secondPattern,
        string $path,
        string $expectedPattern
    ) {
        $securityStrategies = [
            $firstPattern => Mockery::mock(SecurityStrategyInterface::class),
            $secondPattern => Mockery::mock(SecurityStrategyInterface::class),
        ];
        $apiManager = $this->createApiManager($securityStrategies);

        $result = $apiManager->getSecurityStrategy(Request::create($path));

        $this->assertSame($securityStrategies[$expectedPattern], $result);
    }

    public function providePathsOfOverlappingUriPatterns(): array
    {
        $admin = '#^/v1/.*/admin#';
        $notAdmin = '#^/v1/(?!.*/admin)#';
        $public = '#^/v1/public$#';
        $general = '#^/v1/#';
        $encodedFiles = '#^/files/a%20b/#';
        $files = '#^/files/#';
        $notAdminPrefix = '#^/v1/(?!admin)#';
        $adminPrefix = '#^/v1/admin#';
        $notSecret = '#^/public/(?!.*secret)#';
        $any = '#^/#';
        $singleFile = '#^/files/[^/]+$#';
        $utf8Files = '#^/files/#u';
        $notItems = '#^/(?!items)#';
        $item = '#^/items/\d+$#';
        $fileWithoutSpaces = '#^/files/\S+$#';

        return [
            'plain path' => [$admin, $general, '/v1/x/admin', $admin],
            'encoded letter' => [$admin, $general, '/v1/x/adm%69n', $admin],
            'encoded newline' => [$admin, $general, '/v1/x%0A/admin', $admin],
            'encoded newline together with an encoded letter' => [$admin, $general, '/v1/x%0A/adm%69n', $admin],
            'path of the later pattern only' => [$admin, $general, '/v1/x/data', $general],
            'first pattern matches only the raw path' => [$encodedFiles, $files, '/files/a%20b/x', $files],
            'first pattern excludes a prefix' => [$notAdminPrefix, $adminPrefix, '/v1/adm%69n/users', $adminPrefix],
            'first pattern excludes a word' => [$notSecret, $any, '/public/x/s%65cret', $any],
            'first pattern excludes a slash' => [$singleFile, $files, '/files/a%2Fsecret', $files],
            'first pattern excludes a later path segment' => [$notAdmin, $admin, '/v1/x/adm%69n', $admin],
            'second pattern matches only the fully decoded path' => [$notItems, $item, '/it%65ms/5%0A', $item],
            'first pattern excludes a decoded space' => [$fileWithoutSpaces, $files, '/files/a%20b', $files],
            'first pattern is utf-8 and the decoded path is not' => [$utf8Files, $any, '/files/%FF', $any],
            'first pattern excludes the path with a lookahead' => [$notAdmin, $admin, '/v1/x%0A/admin', $admin],
            'first pattern matches only before a decoded newline' => [$public, $general, '/v1/public%0A', $general],
        ];
    }

    /**
     * @param SecurityStrategyInterface[] $securityStrategies security strategies of the APIs, by uri pattern
     */
    private function createApiManager(array $securityStrategies): ApiManager
    {
        $logger = new NullLogger();
        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get');

        $apiManager = new ApiManager(
            new FormatDetector($logger),
            $logger,
            Mockery::mock(ValidatorInterface::class),
            Mockery::mock(NormalizerInterface::class)
        );
        foreach ($securityStrategies as $uriPattern => $securityStrategy) {
            $restApi = new RestApi($container, $logger);
            $restApi->setSecurityStrategy($securityStrategy);
            $apiManager->addApiByUriPattern($restApi, $uriPattern);
        }

        return $apiManager;
    }
}
