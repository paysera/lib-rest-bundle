<?php

namespace Paysera\Bundle\RestBundle\Listener;

use ErrorException;
use Exception;
use Paysera\Bundle\RestBundle\Cache\ResponseAwareCacheStrategy;
use Paysera\Bundle\RestBundle\Service\ExceptionLogger;
use Paysera\Bundle\RestBundle\Service\ParameterToEntityMapBuilder;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Component\Serializer\Entity\NormalizationContext;
use Paysera\Component\Serializer\Factory\ContextAwareNormalizerFactory;
use Paysera\Component\Serializer\Normalizer\ContextAwareNormalizerInterface;
use Symfony\Component\HttpFoundation\Request;
use Paysera\Bundle\RestBundle\Entity\RestResponse;
use Paysera\Component\Serializer\Exception\InvalidDataException;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Component\Serializer\Exception\EncodingException;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Service\RequestLogger;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Psr\Log\LoggerInterface;
use Throwable;

class RestListener
{
    private $logger;
    private $requestLogger;
    private $normalizerFactory;
    private $apiManager;
    private $parameterToEntityMapBuilder;
    private $exceptionLogger;

    /**
     * @var LoggerInterface[]
     */
    private $loggersCache;

    private $requestApiResolver;

    private $locales;

    public function __construct(
        ApiManager $apiManager,
        ContextAwareNormalizerFactory $normalizerFactory,
        LoggerInterface $logger,
        ParameterToEntityMapBuilder $parameterToEntityMapBuilder,
        RequestLogger $requestLogger,
        ExceptionLogger $exceptionLogger,
        RequestApiResolver $requestApiResolver,
        array $locales
    ) {
        $this->apiManager = $apiManager;
        $this->normalizerFactory = $normalizerFactory;
        $this->logger = $logger;
        $this->parameterToEntityMapBuilder = $parameterToEntityMapBuilder;
        $this->requestLogger = $requestLogger;
        $this->exceptionLogger = $exceptionLogger;
        $this->requestApiResolver = $requestApiResolver;
        $this->locales = $locales;

        $this->loggersCache = array();
    }

    public function onKernelRequest(RequestEvent $event)
    {
        $request = $event->getRequest();

        if ($this->isRestRequest($request)) {
            $locale = $request->query->get('locale');

            if ($locale !== null) {
                $request->setLocale($locale);
            } else {
                $preferredLanguage = $request->getPreferredLanguage($this->locales);

                if (
                    $preferredLanguage !== null
                    && count($this->locales) > 0
                    && in_array($preferredLanguage, $request->getLanguages(), true)
                ) {
                    $request->setLocale($preferredLanguage);
                }
            }

            $request->query->remove('locale');
        }
    }

    /**
     * Ran on kernel.controller event
     *
     * @param KernelEvent $event
     *
     * @throws ApiException
     * @throws InvalidDataException
     * @throws Exception
     */
    public function onKernelController(KernelEvent $event)
    {
        /** @var $request Request */
        $request = $event->getRequest();
        $logger = $this->getLogger($request);

        $logger->debug(
            'Handling kernel.controller',
            array($this->describeController($request->attributes->get('_controller')))
        );

        $parts = $this->apiManager->getRequestLoggingParts($request);
        if ($parts !== null) {
            $this->requestLogger->log($request, $parts);
        }

        $securityStrategy = $this->apiManager->getSecurityStrategy($request);
        if ($securityStrategy !== null && !$securityStrategy->isAllowed($request)) {
            throw new ApiException(ApiException::FORBIDDEN, 'Access to this API is forbidden for current client');
        }

        $this->handleRequestWithRequestQueryMapper($request);

        $this->handleRequestWithRequestMapper($request);

        $parameterToEntityMap = $this->parameterToEntityMapBuilder->buildParameterToEntityMap($request);
        foreach ($parameterToEntityMap as $parameterName => $entity) {
            $request->attributes->add(
                array($parameterName => $entity)
            );
        }
    }

    /**
     * Ran on kernel.view event
     *
     * @param ViewEvent $event
     */
    public function onKernelView(ViewEvent $event)
    {
        /** @var $request Request */
        $request = $event->getRequest();
        $logger = $this->getLogger($request);

        $logger->debug('Handling kernel.view', array($this->describeLoggedValue($event->getControllerResult())));

        if (!$this->isRestRequest($request)) {
            $logger->debug('Not rest request');

            return;
        }

        $result = $event->getControllerResult();
        if ($result instanceof RestResponse) {
            $headers = $result->getHeaders();
            $options = $result->getOptions();
            $result = $result->getResponse();
        } else {
            $headers = array();
            $options = array();
        }

        $response = new Response(null, 200, $headers);

        $cacheStrategy = $this->apiManager->getCacheStrategy($request, $options);

        $maxAge = null;
        $etag = null;
        if ($cacheStrategy !== null) {
            $maxAge = $cacheStrategy->getMaxAge();

            $modifiedAt = $cacheStrategy->getModifiedAt($result);
            if ($modifiedAt !== null) {
                $logger->debug(
                    'Setting modified at',
                    array($modifiedAt->format(DATE_ATOM), $request->headers->get('If-Modified-Since'))
                );
                $response->setLastModified($modifiedAt);
                $etag = $modifiedAt->getTimestamp();
                if ($response->isNotModified($request)) {
                    $logger->debug('Response not modified - returning 304');
                    $response->setEtag($etag);
                    $event->setResponse($response);
                    return;
                }
            }
        }

        $response->setMaxAge($maxAge === null ? 0 : $maxAge);

        if ($cacheStrategy !== null && $cacheStrategy instanceof ResponseAwareCacheStrategy) {
            $cacheStrategy->setResponse($response);
        } else {
            $responseHeaders = $response->headers;

            $responseHeaders->removeCacheControlDirective('public');
            $responseHeaders->addCacheControlDirective('no-store, no-cache, must-revalidate, private');
        }

        if ($result !== null) {
            $responseMapper = $this->apiManager->getResponseMapper($request, $options);
            if ($responseMapper === null) {
                $logger->debug('No response mapper set');

                return;
            }

            $fields = $request->query->get('fields');
            if ($fields !== null && is_string($fields) && $fields !== '') {
                if (!$responseMapper instanceof ContextAwareNormalizerInterface) {
                    $responseMapper = $this->normalizerFactory->create($responseMapper);
                }
                $context = new NormalizationContext();
                $context->setFields(array($fields));
                $content = $responseMapper->mapFromEntity($result, $context);
            } else {
                $content = $responseMapper->mapFromEntity($result);
            }

            $encoder = $this->apiManager->getEncoder($request, $options);
            $response->headers->set('Content-Type', $encoder->getContentType());
            $responseContent = $encoder->encode($content);

            $logger->debug('Encoded data, setting response');
        } else {
            $response->setStatusCode(204);
            $responseContent = null;

            $logger->debug('Empty response(code: 204)');
        }

        $response->setContent($responseContent);

        if ($responseContent === null) {
            $responseContent = '';
        }

        $response->setEtag($etag === null ? hash('sha256', $responseContent) : $etag);
        $response->headers->set('X-Frame-Options', 'DENY');

        $event->setResponse($response);
    }

    /**
     * Ran on kernel.exception event
     *
     * @param ExceptionEvent $event
     */
    public function onKernelException(ExceptionEvent $event)
    {
        /** @var $request Request */
        $request = $event->getRequest();
        $logger = $this->getLogger($request);

        $logger->debug('Handling kernel.exception');

        $throwable = $event->getThrowable();
        $exception = $throwable instanceof Exception ? $throwable : $this->createExceptionFromError($throwable);

        $logger->debug('Exception class', array(get_class($throwable)));

        try {
            $response = $this->apiManager->getResponseForException($request, $exception);
        } catch (Throwable $failure) {
            if ($throwable instanceof Exception) {
                throw $failure;
            }
            $logger->warning(
                'PHP error could not be answered by the API, it is left to other listeners',
                array('exception' => $failure)
            );

            return;
        }
        if ($response !== null) {
            $event->setResponse($response);
            $logger->debug('Setting error response', array($response->getStatusCode()));

            $this->exceptionLogger->log($logger, $response, $exception);
        }
    }

    /**
     * Wraps PHP error so that it is handled and logged as any other unexpected exception
     */
    private function createExceptionFromError(Throwable $error): ErrorException
    {
        return new ErrorException($error->getMessage(), 0, E_ERROR, $error->getFile(), $error->getLine(), $error);
    }

    /**
     * Validates entity
     *
     * @param Request $request Request to get validation group
     * @param object  $entity  Entity to be validated
     *
     * @throws ApiException
     */
    protected function validateEntity($request, $entity)
    {
        try {
            $validationGroups = $this->apiManager->getValidationGroups($request);
            if (is_array($validationGroups) && count($validationGroups) > 0) {
                $this->getLogger($request)->debug('Validating entity', array($this->describeLoggedValue($entity)));

                $propertiesValidator = $this->apiManager->createPropertiesValidator($request);
                if ($propertiesValidator !== null) {
                    $propertiesValidator->validate($entity, $validationGroups);
                }
            }
        } catch (InvalidDataException $exception) {
            $this->getLogger($request)->notice(
                'Invalid data exception caught',
                ['invalid properties' => $this->describeInvalidPropertyNames($exception->getProperties() ?? [])]
            );
            $this->handleException($exception);
        }
    }

    /**
     * Handles request with request mapper
     *
     * @param Request $request
     *
     * @throws ApiException
     */
    protected function handleRequestWithRequestMapper($request)
    {
        $requestMapper = $this->apiManager->getRequestMapper($request);
        if ($requestMapper !== null) {
            $content = $request->getContent();
            if ($content == '') {
                $data = null;
            } else {
                try {
                    $data = $this->apiManager->getDecoder($request)->decode($content);
                } catch (EncodingException $exception) {
                    throw new ApiException(
                        ApiException::INVALID_REQUEST,
                        'Content of request is not valid in this format'
                    );
                }
            }
            $entity = null;
            try {
                $entity = $requestMapper->mapToEntity($data);
            } catch (InvalidDataException $exception) {
                $this->handleException($exception);
            }
            $this->getLogger($request)->debug(
                'Mapped data to entity',
                ['entity' => $this->describeLoggedValue($entity)]
            );

            $this->validateEntity($request, $entity);

            $request->attributes->add(array($requestMapper->getName() => $entity));
        }
    }

    /**
     * Handle request with request query mapper
     *
     * @param Request $request
     *
     * @throws ApiException
     */
    protected function handleRequestWithRequestQueryMapper($request)
    {
        $requestQueryMapper = $this->apiManager->getRequestQueryMapper($request);
        if ($requestQueryMapper !== null) {
            $entity = null;
            try {
                $entity = $requestQueryMapper->mapToEntity($request->query->all());
            } catch (InvalidDataException $exception) {
                $this->handleException($exception);
            }
            $this->getLogger($request)->debug('Mapped query data to entity', [
                'entity' => $this->describeLoggedValue($entity),
            ]);

            $this->validateEntity($request, $entity);

            $request->attributes->add(array($requestQueryMapper->getName() => $entity));
        }
    }

    /**
     * Throws given InvalidDataException as ApiException
     *
     * @param InvalidDataException $exception
     *
     * @throws ApiException
     */
    protected function handleException(InvalidDataException $exception)
    {
        throw new ApiException(
            $exception->getCustomCode() ?: ApiException::INVALID_PARAMETERS,
            $exception->getMessage(),
            null,
            $exception,
            $exception->getProperties(),
            null,
            $exception->getViolations()
        );
    }

    private function isRestRequest(Request $request): bool
    {
        return $this->requestApiResolver->getApiForRequest($request) !== null;
    }

    /**
     * @param Request $request
     * @return LoggerInterface
     */
    private function getLogger(Request $request)
    {
        $apiKey = $this->requestApiResolver->getApiKeyForRequest($request);
        if (isset($this->loggersCache[$apiKey])) {
            return $this->loggersCache[$apiKey];
        }

        $logger = $this->apiManager->getLogger($request);
        if ($logger === null) {
            $logger = $this->logger;
        }
        $this->loggersCache[$apiKey] = $logger;

        return $logger;
    }

    /**
     * @param mixed $controller
     */
    private function describeController($controller): string
    {
        if (is_string($controller)) {
            return $controller;
        }

        if ($this->isClassAndMethodPair($controller)) {
            return (is_object($controller[0]) ? get_class($controller[0]) : $controller[0]) . '::' . $controller[1];
        }

        return $this->describeLoggedValue($controller);
    }

    /**
     * @param mixed $controller
     */
    private function isClassAndMethodPair($controller): bool
    {
        return is_array($controller)
            && count($controller) === 2
            && isset($controller[0], $controller[1])
            && (is_string($controller[0]) || is_object($controller[0]))
            && is_string($controller[1]);
    }

    /**
     * @param mixed $value
     */
    private function describeLoggedValue($value): string
    {
        return is_object($value) ? get_class($value) : gettype($value);
    }

    private function describeInvalidPropertyNames(array $properties): array
    {
        $names = [];
        foreach (array_keys($properties) as $propertyPath) {
            $name = $this->stripArrayKeys((string)$propertyPath);
            if ($name !== '') {
                $names[$name] = $name;
            }
        }

        return array_values($names);
    }

    private function stripArrayKeys(string $propertyPath): string
    {
        $firstBracket = strpos($propertyPath, '[');
        if ($firstBracket === false) {
            return $propertyPath;
        }

        $lastBracket = strrpos($propertyPath, ']');
        $nameAfterKeys = $lastBracket !== false && $lastBracket > $firstBracket
            ? $this->cutAtOpenBracket(substr($propertyPath, $lastBracket + 1))
            : '';

        return trim(substr($propertyPath, 0, $firstBracket) . $nameAfterKeys, '.');
    }

    private function cutAtOpenBracket(string $text): string
    {
        $openBracket = strpos($text, '[');

        return $openBracket === false ? $text : substr($text, 0, $openBracket);
    }
}
