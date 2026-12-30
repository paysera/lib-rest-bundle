<?php

namespace Paysera\Bundle\RestBundle\Tests\DependencyInjection;

use Paysera\Bundle\RestBundle\DependencyInjection\PayseraRestExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class PayseraRestExtensionTest extends TestCase
{
    /**
     * @dataProvider provideTraceIdConfigs
     */
    public function testTraceIdInErrorResponsesIsEnabledOnlyBySetting(array $configs, bool $expectedEnabled)
    {
        $container = new ContainerBuilder();

        (new PayseraRestExtension())->load($configs, $container);

        $calls = $container->getDefinition('paysera_rest.api_manager')->getMethodCalls();
        $this->assertSame($expectedEnabled, in_array(['setErrorTraceIdEnabled', [true]], $calls, true));
    }

    public function provideTraceIdConfigs(): array
    {
        return [
            'no configuration' => [[], false],
            'turned off' => [[['error_trace_id' => false]], false],
            'turned on' => [[['error_trace_id' => true]], true],
        ];
    }

    public function testMethodNotAllowedIsConfiguredByDefault()
    {
        $container = new ContainerBuilder();

        (new PayseraRestExtension())->load([], $container);

        $calls = $container->getDefinition('paysera_rest.error_config')->getMethodCalls();
        $this->assertContains(
            ['configure', ['method_not_allowed', 405, 'Provided method not allowed for this url']],
            $calls,
            '',
            false,
            true,
            true
        );
    }
}
