<?php

namespace Paysera\Bundle\RestBundle\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Exception;

class ExceptionLogger
{
    public function log(LoggerInterface $logger, Response $response, Exception $exception)
    {
        $message = $exception->getMessage();
        $context = ['exception' => $exception];
        if ($this->isRouteMiss($exception)) {
            $message = 'No route found';
            $context = ['status_code' => $response->getStatusCode(), 'exception_class' => get_class($exception)];
        }

        if ($response->getStatusCode() === 500) {
            $logger->error($message, $context);
        } elseif ($response->getStatusCode() === 404) {
            $logger->notice($message, $context);
        } else {
            $logger->warning($message, $context);
        }
    }

    private function isRouteMiss(Exception $exception)
    {
        foreach ([$exception, $exception->getPrevious()] as $candidate) {
            if ($candidate instanceof ResourceNotFoundException || $candidate instanceof MethodNotAllowedException) {
                return true;
            }
        }

        return false;
    }
}
