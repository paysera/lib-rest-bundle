<?php

namespace Paysera\Bundle\RestBundle;

use Exception;
use Paysera\Bundle\ApiBundle\Exception\ApiException as ApiBundleApiException;
use Paysera\Bundle\RestBundle\Cache\CacheStrategyInterface;
use Paysera\Bundle\RestBundle\Normalizer\NameAwareDenormalizerInterface;
use Paysera\Bundle\RestBundle\Resolver\AttributeResolverInterface;
use Paysera\Bundle\RestBundle\Security\SecurityStrategyInterface;
use Paysera\Bundle\RestBundle\Service\PropertyPathConverter\PathConverter;
use Paysera\Component\Normalization\Exception\InvalidDataException as NormalizationInvalidDataException;
use Paysera\Component\ObjectWrapper\Exception\InvalidItemException;
use Paysera\Component\Serializer\Entity\Violation;
use Paysera\Component\Serializer\Exception\InvalidDataException;
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use Paysera\Component\Serializer\Validation\PropertiesAwareValidator;
use Paysera\Component\Serializer\Validation\PropertyPathConverterInterface;
use Paysera\Pagination\Exception\InvalidCursorException;
use Paysera\Pagination\Exception\InvalidOrderByException;
use Paysera\Pagination\Exception\TooLargeOffsetException;
use RuntimeException;
use Throwable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ConfigurationException;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use Paysera\Component\Serializer\Encoding\DecoderInterface;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Bundle\RestBundle\Entity\Error;
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Bundle\RestBundle\Exception\ApiException;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ApiManager
{
    const TRACE_ID_HEADER = 'Paysera-Trace-Id';
    const TRACE_ID_MAX_LENGTH = 200;
    const TRACE_ID_PATTERN = '/^[A-Za-z0-9._-]+\z/';

    /**
     * Error code and message by status code, for HTTP exceptions with a status code that has no handling of its own.
     * Message of the exception is not used as it's intended for developers, not for clients. Where no message is
     * given, message of the error code is used
     */
    private static $clientErrors = [
        406 => [ApiException::NOT_ACCEPTABLE, null],
        409 => [ApiException::CONFLICT, 'Request conflicts with the current state of the resource'],
        410 => [ApiException::GONE, 'Resource is no longer available'],
        412 => [ApiException::PRECONDITION_FAILED, 'Precondition given in the request failed'],
        415 => [ApiException::UNSUPPORTED_MEDIA_TYPE, 'Format of the request content is not supported'],
        422 => [ApiException::UNPROCESSABLE_ENTITY, 'Request content cannot be processed'],
        429 => [ApiException::RATE_LIMIT_EXCEEDED, 'Too many requests'],
    ];

    /**
     * @var RestApi[]
     */
    private $apiByUriPattern;

    /**
     * @var RestApi[]
     */
    private $apiByKey;

    /**
     * @var EncoderInterface[]
     */
    private $encoders;

    /**
     * @var DecoderInterface[]
     */
    private $decoders;

    private $errorConfig;

    private $validator;

    private $errorNormalizer;

    private $logger;

    /**
     * @var bool
     */
    private $errorTraceIdEnabled = false;

    /**
     * @var string
     */
    private $routingAttribute;

    /**
     * @var PropertyPathConverterInterface|null
     */
    private $propertyPathConverter;

    private $formatDetector;

    /**
     * @param FormatDetector     $formatDetector
     * @param LoggerInterface    $logger
     * @param ValidatorInterface $validator
     * @param NormalizerInterface $errorNormalizer
     * @param string             $routingAttribute
     */
    public function __construct(
        FormatDetector $formatDetector,
        LoggerInterface $logger,
        ValidatorInterface $validator,
        NormalizerInterface $errorNormalizer,
        $routingAttribute = 'api_key'
    ) {
        $this->logger = $logger;
        $this->formatDetector = $formatDetector;
        $this->validator = $validator;
        $this->errorNormalizer = $errorNormalizer;
        $this->routingAttribute = $routingAttribute;
        $this->errorConfig = new ErrorConfig();

        $this->apiByUriPattern = [];
        $this->apiByKey = [];
        $this->encoders = [];
        $this->decoders = [];
    }

    /**
     * Adds API to manager. Should be called from configuration or dependency injection compiler
     *
     * @param RestApi $restApi
     * @param string  $uriPattern
     */
    public function addApiByUriPattern(RestApi $restApi, $uriPattern)
    {
        $this->apiByUriPattern[$uriPattern] = $restApi;
    }

    /**
     * Adds API to manager. Should be called from configuration or dependency injection compiler
     *
     * @param RestApi $restApi
     * @param string  $apiKey
     */
    public function addApiByKey(RestApi $restApi, $apiKey)
    {
        $this->apiByKey[$apiKey] = $restApi;
    }

    /**
     * Adds encoder
     *
     * @param EncoderInterface $encoder
     * @param string           $format
     */
    public function addEncoder(EncoderInterface $encoder, $format)
    {
        $this->encoders[$format] = $encoder;
    }

    /**
     * Adds decoder
     *
     * @param DecoderInterface $decoder
     * @param string           $format
     */
    public function addDecoder(DecoderInterface $decoder, $format)
    {
        $this->decoders[$format] = $decoder;
    }

    /**
     * Sets errorConfig
     *
     * @param ErrorConfig $errorConfig
     */
    public function setErrorConfig($errorConfig)
    {
        $this->errorConfig = $errorConfig;
    }

    /**
     * When enabled, the error response has the trace_id field with the value of the Paysera-Trace-Id header
     * of the request
     *
     * @param bool $errorTraceIdEnabled
     */
    public function setErrorTraceIdEnabled($errorTraceIdEnabled)
    {
        $this->errorTraceIdEnabled = $errorTraceIdEnabled;
    }

    /**
     * Creates response for exception if some API is answering to this request.
     * If not, null is returned
     *
     * @param Request    $request
     * @param Exception $exception
     *
     * @throws Exception|ApiException
     * @throws Exception
     * @return Response|null
     */
    public function getResponseForException(Request $request, Exception $exception)
    {
        try {
            $api = $this->getApiForRequest($request);
        } catch (RuntimeException $e) {
            return new Response('', 500);
        }

        if ($api) {
            $error = $this->createErrorFromException($exception);
            $this->fillErrorDefaults($error, $api);
            if ($this->errorTraceIdEnabled) {
                $error->setTraceId($this->findTraceId($request));
            }
            try {
                $encoder = $this->getEncoderForApi($request, $api);
                $result = $encoder->encode($this->errorNormalizer->mapFromEntity($error));
                $headers = array('Content-Type' => $encoder->getContentType());
            } catch (ApiException $exception) {
                if ($exception->getErrorCode() !== $exception::NOT_ACCEPTABLE) {
                    throw $exception;
                }
                $result = $error->getMessage();
                $headers = array('Content-Type' => 'text/plain');
                try {
                    $formats = $api->getAvailableResponseFormats();
                    $encoder = $this->findEncoderForFormat($api, reset($formats));
                    $encoded = $encoder !== null
                        ? $encoder->encode($this->errorNormalizer->mapFromEntity($error))
                        : null
                    ;
                    // Plain, the encoder of the txt and image formats, returns the data it was given
                    if (is_string($encoded) && $encoded !== '') {
                        $headers = array('Content-Type' => $encoder->getContentType());
                        $result = $encoded;
                    }
                } catch (Throwable $encodingException) {
                    $this->logger->warning(
                        'Error could not be encoded in the first format of the API, answering in plain text',
                        array('exception' => $encodingException)
                    );
                }
            }
            return new Response($result, $error->getStatusCode(), $headers);
        }
        return null;
    }

    /**
     * Returns request mapper for this request
     *
     * @param Request $request
     *
     * @return NameAwareDenormalizerInterface|null
     */
    public function getRequestMapper(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getRequestMapper($request->attributes->get('_controller'));
        }
        return null;
    }

    /**
     * Returns request query mapper for this request
     *
     * @param Request $request
     *
     * @return NameAwareDenormalizerInterface|null
     */
    public function getRequestQueryMapper(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getRequestQueryMapper($request->attributes->get('_controller'));
        }
        return null;
    }

    /**
     * Returns validation group for this request
     * 
     * @param Request $request
     * 
     * @return array
     */
    public function getValidationGroups(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getValidationGroups($request->attributes->get('_controller'));
        }
        
        return null;
    }
    /**
     * @param Request $request
     *
     * @return PropertiesAwareValidator|null
     */
    public function createPropertiesValidator(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            $pathConverters = $api->getPropertyPathConverters($request->attributes->get('_controller'));
            if ($this->propertyPathConverter !== null) {
                $pathConverters[] = $this->propertyPathConverter;
            }

            $propertyPathConverter = count($pathConverters) > 0
                ? new PathConverter($pathConverters)
                : null
            ;

            return new PropertiesAwareValidator($this->validator, $propertyPathConverter);
        }

        return null;
    }

    /**
     * returns if controlers request body should be logged or not
     *
     * @param Request $request
     *
     * @return array|null
     */
    public function getRequestLoggingParts(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getRequestLoggingParts($request->attributes->get('_controller'));
        }
        return null;
    }

    /**
     * Returns request query mapper for this request
     *
     * @param Request $request
     *
     * @return AttributeResolverInterface[]
     */
    public function getRequestAttributeResolvers(Request $request)
    {
        $requestAttrResolvers = array();

        $api = $this->getApiForRequest($request);
        if ($api) {
            $requestAttrResolvers  = $api->getRequestAttributeResolvers($request->attributes->get('_controller'));
        }
        return $requestAttrResolvers;
    }

    /**
     * Returns response mapper for this request
     *
     * @param Request $request
     * @param array   $options
     *
     * @return NormalizerInterface|null
     */
    public function getResponseMapper(Request $request, array $options = array())
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getResponseMapper($request->attributes->get('_controller'), $options);
        }
        return null;
    }

    /**
     * Returns cache strategy for this request
     *
     * @param Request $request
     * @param array   $options
     *
     * @return CacheStrategyInterface|null
     */
    public function getCacheStrategy(Request $request, array $options = array())
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getCacheStrategy($request->attributes->get('_controller'), $options);
        }
        return null;
    }

    /**
     * Returns encoder for this request
     *
     * @param Request $request
     * @param array   $options
     *
     * @return EncoderInterface|null
     */
    public function getEncoder(Request $request, array $options = array())
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $this->getEncoderForApi($request, $api, $options);
        }
        return null;
    }

    /**
     * Returns decoder for this request
     *
     * @param Request $request
     *
     * @return DecoderInterface|null
     */
    public function getDecoder(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $this->getDecoderForApi($request, $api);
        }
        return null;
    }

    /**
     * Returns security strategy for this request
     *
     * @param Request $request
     *
     * @return SecurityStrategyInterface|null
     */
    public function getSecurityStrategy(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getSecurityStrategy();
        }
        return null;
    }

    /**
     * @param PropertyPathConverterInterface|null $propertyPathConverter
     * 
     * @return $this
     */
    public function setPropertyPathConverter($propertyPathConverter)
    {
        $this->propertyPathConverter = $propertyPathConverter;

        return $this;
    }

    public function getLogger(Request $request)
    {
        $api = $this->getApiForRequest($request);
        if ($api) {
            return $api->getLogger();
        }
        return null;
    }

    public function getApiKeyForRequest(Request $request)
    {
        return $request->attributes->get($this->routingAttribute);
    }

    /**
     * Finds API for this request. Returns null if none found
     *
     * @param Request $request
     *
     * @throws RuntimeException
     * @return RestApi|null
     */
    protected function getApiForRequest(Request $request)
    {
        $apiKey = $this->getApiKeyForRequest($request);
        if ($apiKey !== null) {
            if (!isset($this->apiByKey[$apiKey])) {
                throw new RuntimeException('Api not registered with such key: ' . $apiKey);
            }
            return $this->apiByKey[$apiKey];
        }

        $path = $request->getPathInfo();
        $pathWithEncodedNewlines = rawurldecode(str_ireplace('%0A', '%250A', $path));

        // The raw path goes last: a pattern that excludes a path would match its still-encoded text.
        foreach ([$pathWithEncodedNewlines, rawurldecode($path), $path] as $pathForm) {
            foreach ($this->apiByUriPattern as $uriPattern => $api) {
                if (preg_match($uriPattern, $pathForm)) {
                    return $api;
                }
            }
        }

        return null;
    }

    /**
     * Creates Error entity from given exception
     *
     * @param Exception $exception
     *
     * @return Error
     */
    protected function createErrorFromException(Exception $exception)
    {
        if ($exception instanceof ApiException) {
            return Error::create()
                ->setCode($exception->getErrorCode())
                ->setMessage($exception->getMessage())
                ->setStatusCode($exception->getStatusCode())
                ->setProperties($exception->getProperties())
                ->setData($exception->getData())
                ->setViolations($exception->getViolations())
            ;
        } elseif ($exception instanceof ApiBundleApiException) {
            return $this->createErrorFromApiBundleException($exception);
        } elseif ($exception instanceof InvalidDataException) {
            return Error::create()
                ->setCode(ApiException::INVALID_PARAMETERS)
                ->setMessage($exception->getMessage())
                ->setStatusCode(400)
                ->setProperties($exception->getProperties())
                ->setViolations($exception->getViolations())
            ;
        } elseif (
            $exception instanceof NormalizationInvalidDataException
            || $exception instanceof InvalidItemException
            || $exception instanceof InvalidOrderByException
        ) {
            return Error::create()->setCode(ApiException::INVALID_PARAMETERS)->setMessage($exception->getMessage());
        } elseif ($exception instanceof TooLargeOffsetException) {
            return Error::create()->setCode(ApiException::OFFSET_TOO_LARGE)->setMessage($exception->getMessage());
        } elseif ($exception instanceof InvalidCursorException) {
            return Error::create()
                ->setCode(ApiException::INVALID_CURSOR)
                ->setMessage($exception->getMessage() ?: 'Provided cursor is invalid')
            ;
        } elseif ($exception instanceof AuthenticationCredentialsNotFoundException) {
            return Error::create()->setCode(ApiException::UNAUTHORIZED)->setMessage('No authorization data found');
        } elseif ($exception instanceof AuthenticationException) {
            $error = Error::create()->setCode(ApiException::UNAUTHORIZED);
            if ($exception->getCode() === 999) {
                $error->setMessage($exception->getMessage());
            }
            return $error;
        } elseif ($exception instanceof AccessDeniedException) {
            return Error::create()->setCode(ApiException::FORBIDDEN)->setMessage($exception->getMessage());
        } elseif ($exception instanceof AccessDeniedHttpException) {
            return Error::create()->setCode(ApiException::FORBIDDEN)->setMessage($exception->getMessage());
        } elseif ($exception instanceof ResourceNotFoundException || $exception instanceof NotFoundHttpException) {
            return Error::create()->setCode(ApiException::NOT_FOUND)->setMessage('Provided url not found')->setStatusCode(404);
        } elseif ($exception instanceof MethodNotAllowedException) {
            return Error::create()
                ->setCode(ApiException::METHOD_NOT_ALLOWED)
                ->setMessage('Provided method not allowed for this url')
                ->setStatusCode(405)
            ;
        } elseif ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
            if ($exception->getStatusCode() === 405 || $exception->getStatusCode() === 404) {
                return Error::create()
                    ->setCode(
                        $exception->getStatusCode() === 405 ? ApiException::METHOD_NOT_ALLOWED : ApiException::NOT_FOUND
                    )
                    ->setStatusCode($exception->getStatusCode())
                    ->setMessage('Used method is not allowed for this url')
                    ;
            } elseif ($exception->getStatusCode() === 401) {
                return Error::create()->setCode(ApiException::UNAUTHORIZED);
            } elseif ($exception->getStatusCode() === 403) {
                return Error::create()->setCode(ApiException::FORBIDDEN);
            } elseif ($exception->getStatusCode() === 400) {
                return Error::create()->setCode(ApiException::INVALID_REQUEST);
            } elseif ($exception->getStatusCode() > 400) {
                $statusCode = $exception->getStatusCode();
                $clientError = isset(self::$clientErrors[$statusCode])
                    ? self::$clientErrors[$statusCode]
                    : [ApiException::INVALID_REQUEST, null]
                ;

                return Error::create()
                    ->setCode($clientError[0])
                    ->setStatusCode($statusCode)
                    ->setMessage($clientError[1])
                ;
            }
        }

        return Error::create()->setCode(ApiException::INTERNAL_SERVER_ERROR)->setStatusCode(500);
    }

    /**
     * Fills error fields with defaults from configuration. Returns the same error object
     *
     * @param Error   $error
     * @param RestApi $api
     *
     * @return Error
     */
    protected function fillErrorDefaults(Error $error, RestApi $api)
    {
        $config = $this->getErrorConfig($api, $error->getCode());
        if (!$error->getMessage() && isset($config['message'])) {
            $error->setMessage($config['message']);
        }
        if (!$error->getUri() && isset($config['uri'])) {
            $error->setUri($config['uri']);
        }
        if (!$error->getStatusCode() && isset($config['statusCode'])) {
            $error->setStatusCode($config['statusCode']);
        }

        return $error;
    }

    /**
     * Returns encoder for this request and API
     *
     * @param Request $request
     * @param RestApi $api
     * @param array   $options
     *
     * @return EncoderInterface
     * @throws Exception|ConfigurationException
     */
    protected function getEncoderForApi(Request $request, RestApi $api, array $options = array())
    {
        $format = $this->formatDetector->getResponseFormat($request, $api->getAvailableResponseFormats());
        $encoder = $this->findEncoderForFormat($api, $format, $options);
        if ($encoder === null) {
            throw new ConfigurationException('Format is not supported: ' . $format);
        }
        return $encoder;
    }

    /**
     * The value is accepted by the rule of TraceIdProvider of paysera/lib-logging-extra-bundle
     *
     * @param Request $request
     *
     * @return string|null
     */
    private function findTraceId(Request $request)
    {
        $traceId = $request->headers->get(self::TRACE_ID_HEADER);
        if (!is_string($traceId) || $traceId === '' || strlen($traceId) > self::TRACE_ID_MAX_LENGTH) {
            return null;
        }

        return preg_match(self::TRACE_ID_PATTERN, $traceId) === 1 ? $traceId : null;
    }

    /**
     * @param RestApi $api
     * @param string  $format
     * @param array   $options
     *
     * @return EncoderInterface|null
     */
    private function findEncoderForFormat(RestApi $api, $format, array $options = array())
    {
        $encoder = $api->getEncoder($format, $options);
        if ($encoder !== null) {
            return $encoder;
        }

        return isset($this->encoders[$format]) ? $this->encoders[$format] : null;
    }

    /**
     * paysera/lib-api-bundle is not required by this bundle. A service that has both can throw its exception
     * in a request handled here
     *
     * @param ApiBundleApiException $exception
     *
     * @return Error
     */
    private function createErrorFromApiBundleException($exception)
    {
        $violations = array();
        foreach ($exception->getViolations() ?: array() as $violation) {
            $violations[] = (new Violation())
                ->setField($violation->getField())
                ->setCode($violation->getCode())
                ->setMessage($violation->getMessage())
            ;
        }

        return Error::create()
            ->setCode($exception->getErrorCode())
            ->setMessage($exception->getMessage())
            ->setStatusCode($exception->getStatusCode())
            ->setProperties($exception->getProperties())
            ->setData($exception->getData())
            ->setViolations($violations)
        ;
    }

    /**
     * Returns decoder for this request and API
     *
     * @param Request $request
     * @param RestApi $api
     *
     * @return DecoderInterface
     * @throws Exception|ConfigurationException
     */
    protected function getDecoderForApi(Request $request, RestApi $api)
    {
        $format = $this->formatDetector->getRequestFormat($request, $api->getAvailableRequestFormats());
        $decoder = $api->getDecoder($format);
        if ($decoder === null) {
            if (!isset($this->decoders[$format])) {
                throw new ConfigurationException('Format is not supported: ' . $format);
            }
            $decoder = $this->decoders[$format];
        }
        return $decoder;
    }

    /**
     * Returns merged configuration for error code
     *
     * @param RestApi $api
     * @param string  $errorCode
     *
     * @return array    available keys: statusCode, message, uri; value can be null
     */
    protected function getErrorConfig(RestApi $api, $errorCode)
    {
        $config = $api->getErrorConfig($errorCode);
        if ($config === null) {
            $config = array();
        }
        $globalConfig = $this->errorConfig->getConfig($errorCode) ?: array('statusCode' => 400);
        foreach ($globalConfig as $key => $value) {
            if (!isset($config[$key])) {
                $config[$key] = $value;
            }
        }
        return $config;
    }

    /**
     * @param Request $request
     * @return bool
     */
    public function isRestRequest(Request $request)
    {
        return $this->getApiForRequest($request) !== null;
    }
}
