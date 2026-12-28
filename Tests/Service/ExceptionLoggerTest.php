<?php

namespace Paysera\Bundle\RestBundle\Tests\Service;

use Exception;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Paysera\Bundle\RestBundle\Service\ExceptionLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class ExceptionLoggerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /**
     * @dataProvider provideLevels
     */
    public function testLogsAtTheLevelOfTheStatusCode(string $expectedLevel, int $statusCode)
    {
        $exception = new Exception('Internal detail');
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive($expectedLevel)->once()->with('Internal detail', ['exception' => $exception]);

        (new ExceptionLogger())->log($logger, new Response('', $statusCode), $exception);
    }

    public function provideLevels(): array
    {
        return [
            'server error' => ['error', 500],
            'not found' => ['notice', 404],
            'method not allowed' => ['warning', 405],
            'bad request' => ['warning', 400],
        ];
    }
}
