<?php

namespace Paysera\Bundle\RestBundle\Tests;

use Mockery;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\RequestApiKeyResolver;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Bundle\RestBundle\Service\RestApiRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

class RequestApiResolverTest extends TestCase
{
    /**
     * @var RestApiRegistry|Mockery\MockInterface
     */
    private $restApiRegistry;

    /**
     * @var RequestApiKeyResolver|Mockery\MockInterface
     */
    private $apiKeyResolver;

    /**
     * @var RequestApiResolver|Mockery\MockInterface
     */
    private $requestApiResolver;

    protected function setUp(): void
    {
        $this->restApiRegistry = Mockery::mock(RestApiRegistry::class);
        $this->apiKeyResolver = Mockery::mock(RequestApiKeyResolver::class);
        $this->requestApiResolver = new RequestApiResolver($this->restApiRegistry, $this->apiKeyResolver);
    }

    public function testGetApiForRequest_MissingApiForApiKey()
    {
        $this->apiKeyResolver->shouldReceive('getApiKeyForRequest')->andReturn('key');
        $this->restApiRegistry->shouldReceive('getApiByKey')->andReturnNull();

        $this->expectException(RuntimeException::class);

        $request = Mockery::mock(Request::class);
        $this->requestApiResolver->getApiForRequest($request);
    }

    public function testGetApiForRequest_ReturnsApiByKey()
    {
        $this->apiKeyResolver->shouldReceive('getApiKeyForRequest')->andReturn('key');

        $restApi = Mockery::mock(RestApi::class);
        $this->restApiRegistry->shouldReceive('getApiByKey')->andReturn($restApi);

        $request = Mockery::mock(Request::class);
        $result = $this->requestApiResolver->getApiForRequest($request);

        $this->assertSame($restApi, $result);
    }

    public function testGetApiForRequest_ReturnsApiByUriPattern()
    {
        $this->apiKeyResolver->shouldReceive('getApiKeyForRequest')->andReturnNull();

        $restApi = Mockery::mock(RestApi::class);
        $this->restApiRegistry->shouldReceive('getApiByUriPattern')->andReturn($restApi);

        $request = Mockery::mock(Request::class);
        $request->shouldReceive('getPathInfo')->andReturn('/foo/bar');

        $this->requestApiResolver->setGlobalApiUriPattern('#^(/foo/bar)$#');

        $result = $this->requestApiResolver->getApiForRequest($request);

        $this->assertSame($restApi, $result);
    }

    public function testGetApiForRequest_ReturnsNullWithoutGlobalUriPattern()
    {
        $this->apiKeyResolver->shouldReceive('getApiKeyForRequest')->andReturnNull();

        $this->restApiRegistry->shouldNotReceive('getApiByUriPattern');

        $request = Mockery::mock(Request::class);
        $request->shouldReceive('getPathInfo')->andReturn('/foo/bar');

        $result = $this->requestApiResolver->getApiForRequest($request);

        $this->assertNull($result);
    }

    public function testGetApiForRequest_ReturnsNullWithoutPregMatch()
    {
        $this->apiKeyResolver->shouldReceive('getApiKeyForRequest')->andReturnNull();

        $this->restApiRegistry->shouldNotReceive('getApiByUriPattern');

        $request = Mockery::mock(Request::class);
        $request->shouldReceive('getPathInfo')->andReturn('/bar/baz');

        $this->requestApiResolver->setGlobalApiUriPattern('#^(/foo/bar)$#');

        $result = $this->requestApiResolver->getApiForRequest($request);

        $this->assertNull($result);
    }

    /**
     * @dataProvider provideUriPatternPaths
     */
    public function testGetApiForRequest_MatchesUriPatternAgainstThePathTheRouterMatches(
        string $pattern,
        string $path,
        bool $expectedToMatch
    ) {
        $restApi = Mockery::mock(RestApi::class);
        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($restApi, $pattern);
        $resolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $resolver->setGlobalApiUriPattern('#(' . str_replace('#', '', $pattern) . ')#');

        $result = $resolver->getApiForRequest(Request::create($path));

        $this->assertSame($expectedToMatch ? $restApi : null, $result);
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
            'encoded newline and encoded letter' => ['#^/v1/.*/admin#', '/v1/x%0A/adm%69n', true],
            'lowercase encoded newline and encoded letter' => ['#^/v1/.*/admin#', '/v1/x%0a/adm%69n', true],
            'encoded newline at the end, which "$" allows' => ['#^/items/\d+$#', '/items/5%0A', true],
        ];
    }

    /**
     * @dataProvider provideOverlappingUriPatternPaths
     */
    public function testGetApiForRequest_ReturnsTheFirstRegisteredApiOfOverlappingUriPatterns(
        string $firstPattern,
        string $secondPattern,
        string $path,
        bool $firstExpected
    ) {
        $firstApi = Mockery::mock(RestApi::class);
        $secondApi = Mockery::mock(RestApi::class);
        $registry = new RestApiRegistry();
        $registry->addApiByUriPattern($firstApi, $firstPattern);
        $registry->addApiByUriPattern($secondApi, $secondPattern);
        $resolver = new RequestApiResolver($registry, new RequestApiKeyResolver());
        $resolver->setGlobalApiUriPattern(
            '#(' . str_replace('#', '', $firstPattern) . ')|(' . str_replace('#', '', $secondPattern) . ')#'
        );

        $result = $resolver->getApiForRequest(Request::create($path));

        $this->assertSame($firstExpected ? $firstApi : $secondApi, $result);
    }

    public function provideOverlappingUriPatternPaths(): array
    {
        return [
            'plain path' => ['#^/v1/.*/admin#', '#^/v1/#', '/v1/x/admin', true],
            'encoded letter' => ['#^/v1/.*/admin#', '#^/v1/#', '/v1/x/adm%69n', true],
            'encoded newline' => ['#^/v1/.*/admin#', '#^/v1/#', '/v1/x%0A/admin', true],
            'encoded newline and encoded letter' => ['#^/v1/.*/admin#', '#^/v1/#', '/v1/x%0A/adm%69n', true],
            'pattern written with a percent-encoded character, which the decoded path does not match' => [
                '#^/files/a%20b/#',
                '#^/files/#',
                '/files/a%20b/x',
                false,
            ],
            'path of the second pattern only' => ['#^/v1/.*/admin#', '#^/v1/#', '/v1/x%0A/data', false],
            'encoded newline in a path the first pattern excludes' => [
                '#^/v1/(?!.*/admin)#',
                '#^/v1/.*/admin#',
                '/v1/x%0A/admin',
                false,
            ],
            'encoded newline after the exact path of the first pattern' => [
                '#^/v1/status$#',
                '#^/v1/#',
                '/v1/status%0A',
                false,
            ],
            'encoded letter in a prefix the first pattern excludes' => [
                '#^/v1/(?!admin)#',
                '#^/v1/admin#',
                '/v1/adm%69n/users',
                false,
            ],
            'encoded letter in a word the first pattern excludes' => [
                '#^/public/(?!.*secret)#',
                '#^/#',
                '/public/x/s%65cret',
                false,
            ],
            'encoded slash in a segment of the first pattern' => [
                '#^/files/[^/]+$#',
                '#^/files/#',
                '/files/a%2Fsecret',
                false,
            ],
            'encoded letter in a path the first pattern excludes' => [
                '#^/v1/(?!.*/admin)#',
                '#^/v1/.*/admin#',
                '/v1/x/adm%69n',
                false,
            ],
            'decoded path of the second pattern and raw path of the first one' => [
                '#^/a%20b/#',
                '#^/a b/\d+$#',
                '/a%20b/5%0A',
                false,
            ],
            'first pattern with the u modifier and a path that does not decode to valid UTF-8' => [
                '#^/private/#u',
                '#^/#',
                '/private/%FF',
                false,
            ],
        ];
    }
}
