<?php

namespace Paysera\Bundle\RestBundle\Tests\Service;

use Exception;
use Paysera\Bundle\RestBundle\Service\ExceptionLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class ExceptionLoggerTest extends TestCase
{
    /**
     * @dataProvider logDataProvider
     */
    public function testLog(Exception $exception, int $statusCode, array $expectedRecords)
    {
        $records = [];
        $logger = $this->createMock(LoggerInterface::class);
        foreach (['error', 'warning', 'notice'] as $level) {
            $logger
                ->method($level)
                ->willReturnCallback(function ($message, array $context = []) use (&$records, $level) {
                    $records[] = [$level, $message, $context];
                })
            ;
        }

        (new ExceptionLogger())->log($logger, new Response('', $statusCode), $exception);

        $this->assertSame($expectedRecords, $records);
    }

    public function logDataProvider(): array
    {
        $routeNotFound = new NotFoundHttpException(
            'No route found for "GET /rest/v1/accounts/EVP0000000000001"',
            new ResourceNotFoundException('No routes found for "/rest/v1/accounts/EVP0000000000001".')
        );
        $methodNotAllowed = new MethodNotAllowedHttpException(
            ['GET'],
            'No route found for "POST /rest/v1/accounts/EVP0000000000001": Method Not Allowed (Allow: GET)',
            new MethodNotAllowedException(['GET'])
        );
        $rawRouteNotFound = new ResourceNotFoundException('No routes found for "/rest/v1/accounts/EVP0000000000001".');
        $entityNotFound = new NotFoundHttpException('Order not found');
        $serverError = new Exception('Database is down');

        return [
            'Route miss logs a fixed message without the path' => [
                $routeNotFound,
                404,
                [['notice', 'No route found', ['status_code' => 404, 'exception_class' => NotFoundHttpException::class]]],
            ],
            'Method mismatch logs a fixed message without the path' => [
                $methodNotAllowed,
                405,
                [['warning', 'No route found', ['status_code' => 405, 'exception_class' => MethodNotAllowedHttpException::class]]],
            ],
            'Unwrapped routing exception logs a fixed message without the path' => [
                $rawRouteNotFound,
                404,
                [['notice', 'No route found', ['status_code' => 404, 'exception_class' => ResourceNotFoundException::class]]],
            ],
            'Not found from application code keeps its message and exception' => [
                $entityNotFound,
                404,
                [['notice', 'Order not found', ['exception' => $entityNotFound]]],
            ],
            'Server error keeps its message and exception' => [
                $serverError,
                500,
                [['error', 'Database is down', ['exception' => $serverError]]],
            ],
        ];
    }
}
