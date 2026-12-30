<?php

declare(strict_types=1);

namespace Paysera\Bundle\RestBundle\Tests\Service;

use Exception;
use Paysera\Bundle\RestBundle\Service\ExceptionLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class ExceptionLoggerTest extends TestCase
{
    /**
     * @dataProvider levelProvider
     */
    public function testLogsAtTheLevelOfTheStatusCode(string $expectedLevel, int $statusCode): void
    {
        $exception = new Exception('Internal detail');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method($expectedLevel)->with('Internal detail', ['exception' => $exception]);
        foreach (array_diff(['error', 'notice', 'warning'], [$expectedLevel]) as $otherLevel) {
            $logger->expects($this->never())->method($otherLevel);
        }

        (new ExceptionLogger())->log($logger, new Response('', $statusCode), $exception);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public function levelProvider(): array
    {
        return [
            'server error' => ['error', 500],
            'not found' => ['notice', 404],
            'method not allowed' => ['warning', 405],
            'bad request' => ['warning', 400],
        ];
    }
}
