<?php

namespace Tests;

use Exception;
use Paysera\Bundle\RestBundle\ApiManager;
use Paysera\Bundle\RestBundle\Entity\Error;
use Paysera\Bundle\RestBundle\Entity\ErrorConfig;
use Paysera\Bundle\RestBundle\Exception\ApiException;
use Paysera\Bundle\RestBundle\RestApi;
use Paysera\Bundle\RestBundle\Service\FormatDetector;
use Paysera\Bundle\RestBundle\Service\RequestApiResolver;
use Paysera\Component\Serializer\Encoding\EncoderInterface;
use Paysera\Component\Serializer\Normalizer\NormalizerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class ApiManagerSecurityErrorsTest extends TestCase
{
    private const UNAUTHORIZED_MESSAGE = 'You have not provided any credentials or they are invalid';

    /**
     * @var Error|null
     */
    private $renderedError;

    /**
     * Clients such as the mobile applications rely on these answers. A request with a wrong signature fails in the
     * authenticator with the code 999, and its message is shown
     *
     * @dataProvider securityErrorProvider
     */
    public function testSecurityErrorKeepsItsAnswer(
        int $expectedStatusCode,
        string $expectedCode,
        string $expectedMessage,
        Exception $exception
    ): void {
        $response = $this->createApiManager()->getResponseForException(new Request(), $exception);

        $this->assertSame($expectedStatusCode, $response->getStatusCode());
        $this->assertSame($expectedCode, $this->renderedError->getCode());
        $this->assertSame($expectedMessage, $this->renderedError->getMessage());
    }

    /**
     * @return array<string, array{int, string, string, Exception}>
     */
    public function securityErrorProvider(): array
    {
        return [
            'client without rights' => [
                403,
                'forbidden',
                'Access Denied.',
                new AccessDeniedException('Access Denied.'),
            ],
            'wrong signature: message of code 999 is shown' => [
                401,
                'unauthorized',
                'Invalid mac value',
                new class('Invalid mac value', 999) extends AuthenticationException {
                },
            ],
            'timestamp out of range: message of code 999 is shown' => [
                401,
                'unauthorized',
                'Timestamp is too old; server time is 1798450000',
                new class('Timestamp is too old; server time is 1798450000', 999) extends AuthenticationException {
                },
            ],
            'timestamp out of range, converted by the MAC bundle to an ApiException' => [
                401,
                'invalid_timestamp',
                'Timestamp is too old; server time is 1798450000',
                new ApiException('invalid_timestamp', 'Timestamp is too old; server time is 1798450000', 401),
            ],
            'failed authentication with another code, such as an unknown MAC id' => [
                401,
                'unauthorized',
                self::UNAUTHORIZED_MESSAGE,
                new AuthenticationException('Internal detail'),
            ],
            'no token found by the authorization checker' => [
                401,
                'unauthorized',
                'No authorization data found',
                new AuthenticationCredentialsNotFoundException('Internal detail'),
            ],
            'access denied by the application' => [
                403,
                'forbidden',
                'Not from this network',
                new AccessDeniedHttpException('Not from this network'),
            ],
            'unexpected error' => [
                500,
                'internal_server_error',
                'Unexpected internal system error',
                new RuntimeException('Internal detail'),
            ],
        ];
    }

    private function createApiManager(): ApiManager
    {
        $api = $this->createMock(RestApi::class);
        $api->method('getAvailableResponseFormats')->willReturn(['json']);
        $requestApiResolver = $this->createMock(RequestApiResolver::class);
        $requestApiResolver->method('getApiForRequest')->willReturn($api);
        $formatDetector = $this->createMock(FormatDetector::class);
        $formatDetector->method('getResponseFormat')->willReturn('json');
        $errorNormalizer = $this->createMock(NormalizerInterface::class);
        $errorNormalizer->method('mapFromEntity')->willReturnCallback(function (Error $error): array {
            $this->renderedError = $error;

            return [];
        });
        $encoder = $this->createMock(EncoderInterface::class);
        $encoder->method('encode')->willReturn('{}');
        $encoder->method('getContentType')->willReturn('application/json');

        $errorConfig = new ErrorConfig();
        $errorConfig->configure('unauthorized', 401, self::UNAUTHORIZED_MESSAGE);
        $errorConfig->configure('forbidden', 403, 'You have no rights to access requested resource');
        $errorConfig->configure('internal_server_error', 500, 'Unexpected internal system error');

        $apiManager = new ApiManager(
            $formatDetector,
            new NullLogger(),
            $this->createMock(ValidatorInterface::class),
            $errorNormalizer,
            $requestApiResolver
        );
        $apiManager->setErrorConfig($errorConfig);
        $apiManager->addEncoder($encoder, 'json');

        return $apiManager;
    }
}
