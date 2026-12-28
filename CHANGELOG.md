# Change Log

## 5.4.0
### Added
- Setting `paysera_rest.error_trace_id`, `false` by default. When it is `true`, an error response that the bundle
  encodes has the field `trace_id` with the value of the `Paysera-Trace-Id` header of the request. The field is left
  out when the header is absent, empty, longer than 200 characters or has characters other than Latin letters,
  digits, `.`, `_` and `-`. A new identifier is never generated

### Changed
- An HTTP exception with a 4xx status code other than 400, 401, 403, 404 and 405 keeps its status code instead of
  becoming `500 internal_server_error`. The error code is `not_acceptable` (406), `conflict` (409), `gone` (410),
  `precondition_failed` (412), `unsupported_media_type` (415), `unprocessable_entity` (422) or `rate_limit_exceeded`
  (429), and `invalid_request` for any other such status code. The message of the exception is not shown
- Such an exception is logged at the `warning` level, not `error`, as its response is no longer a 500
- An HTTP exception with the status code 405 gets the error code `method_not_allowed` instead of `not_found`. This
  includes a request with a method the route does not allow, made to an API that is registered with `uri_pattern`.
  The status code stays 405 and the message stays the same
- A routing `MethodNotAllowedException` thrown by application code gets the status code 405 and the error code
  `method_not_allowed` instead of `404 not_found`, and is logged at the `warning` level, not `notice`
- An `ApiException` of `paysera/lib-api-bundle` thrown in a request to a REST API keeps its error code, status code,
  message, properties, data and violations instead of becoming `500 internal_server_error`. Without a status code it
  takes the one configured for its error code, or 400. It is logged by the status code of the answer, so usually at
  the `warning` level, not `error`
- The exceptions `paysera/lib-api-bundle` throws for invalid input are answered with 400 instead of
  `500 internal_server_error` when they reach this bundle: `invalid_parameters` for `InvalidItemException` of
  `paysera/lib-object-wrapper`, `InvalidDataException` of `paysera/lib-normalization` and `InvalidOrderByException`
  of `paysera/lib-pagination`; `offset_too_large` for its `TooLargeOffsetException`; `invalid_cursor` for its
  `InvalidCursorException`. The message of the exception is shown, as `paysera/lib-api-bundle` does, and the
  exception is logged at the `warning` level, not `error`. The exceptions are recognised by their class, so this
  also applies to a service that has these packages without `paysera/lib-api-bundle`
- When the `Accept` header of a request names no format the API supports, an error is answered in the first
  response format of the API (JSON by default) with the usual error body, instead of `text/plain` with only the
  message. This covers an error of the request and the `406 not_acceptable` given when the result cannot be encoded.
  The status code does not change. `text/plain` stays for an API whose first format has no encoder or an encoder
  that gives no text for an error (`txt` and the image formats), and when encoding the error in that format fails
- A PHP error (`\Error`, such as `TypeError`) thrown in a request to a REST API is answered with
  `500 internal_server_error` in the format of the API and logged at the `error` level, like any other unexpected
  exception. Before, the bundle skipped it and Symfony answered with its own error response. The logged exception is
  an `ErrorException` with the error as its previous one. Listeners of `kernel.exception` with a priority below 10
  no longer get such an error, so, depending on the Symfony version, Symfony's own `critical` record for it may no
  longer be written. A PHP error that the API cannot answer, as when its response format gives no text for an
  error, is left to Symfony as before, with a `warning` record
- `method_not_allowed` is configured by default with the status code 405 and the message "Provided method not allowed
  for this url", so an `ApiException` with this code and no status code gives 405 instead of 400

## 5.3.1
### Security
- An API registered with `uri_pattern` is now also matched against the path info decoded once, the path Symfony's router
  matches. A path with a percent-encoded character, such as `/pri%76ate/` or `%2F`, still reached the controller but
  matched no API, or a broader one registered later, so the security strategy, mappers and error handling of the right
  API were skipped. Every pattern, in registration order, is tried against the path decoded except for `%0A` (`.` does
  not match a newline). Only when none matches, all are tried against the fully decoded path, and only then against the
  raw path (a pattern may contain an encoded character such as `%20`). A request that matched an API before still
  matches one, but it can now be a different API. Routes with an `api_key` are not affected. Check two kinds of pattern:
  - one written with an encoded character, such as `%20`, gets a request only when no pattern matches the decoded path,
    so a broader API registered after it can now take the request. Write it with the decoded character instead
  - one with the `u` modifier matches nothing when the decoded path is not valid UTF-8, such as a path with `%FF`. The
    request can then get a broader API registered later, or none
- The "Request header" debug record of `RequestLogger` (channel `paysera_rest.rest_logger`) no longer carries the
  `Authorization` header. It held the caller's credential: a bearer token, a MAC signature or Basic credentials. The
  record keeps `Content-Type`
- `RestListener::onKernelException()` no longer writes the exception's string form (message and stack trace) to a debug
  record. The record goes to the matched RestApi's logger, or to `paysera_rest.rest_listener` when the request matches
  no RestApi. The message could quote a request credential, such as the nonce of a MAC `Authorization` header. The
  record now carries the exception class only
- The "Setting error response" debug record carries the response status code instead of the response body, which could
  repeat the exception message
- The "Invalid data exception caught" notice record of `RestListener` no longer appends the exception's string form to
  its message. Its context holds only the names of the invalid properties, under `invalid properties`, instead of
  their validation messages. A message can quote another submitted field, such as the compared value of `EqualTo`
  with `propertyPath`. The names carry no array keys or indexes: each keeps only the part before the first `[` and
  the part after the last `]`, so a key that itself contains brackets is dropped too. `[jane@example.com].email` and
  `children[0].iban` are logged as `email` and `children.iban`, each name once. Inside nested collections the middle
  names are dropped as well: `parents[0].children[0].iban` is logged as `parents.iban`
- `ExceptionLogger` is unchanged: its record still carries the exception message, with the exception in its context.
  The message can be a validation message: `ValidatorAwareDenormalizer` uses the first violation message as the
  exception message. An application must not put a request credential into an exception message or a validation
  message
- Debug records of `RestListener` no longer carry whole objects. An application's log normalizer expands every
  property of an object, private ones included, so these records held request and response data. The messages are
  unchanged; their context now holds only class names, the controller name and other scalars:
  - "Handling kernel.controller": the controller name; `Class::method` for a class or object and method pair;
    otherwise the controller's class, or its type when it is not an object
  - "Handling kernel.view": the class of the controller result, or its type when it is not an object, instead of the
    event
  - "Handling kernel.exception": no context instead of the event, which held the exception, its trace and the error
    response. The "Exception class" record that follows still names the exception class
  - "Validating entity", "Mapped data to entity" and "Mapped query data to entity": the class of the entity, or its
    type when it is not an object, instead of the entity
  - "Setting modified at": the modification date as an ATOM string instead of the date object
- `ParameterToEntityMapBuilder` records carry no request data:
  - "Resolved entity from attribute data to " (debug): the class of the resolved entity instead of the entity
  - "Could not find the specified attribute name in the request" (warning): the names of the request attributes
    instead of their values
  - "Could not resolve entity from the attribute value" (warning): the attribute name under `attribute name` instead
    of the attribute value under `attribute value `
- `RestApi::dontLogRequest($controllerKey, 'url')` or `dontLogRequest($controllerKey, 'header')` no longer turns on
  the "Request content" record, which holds the whole request body. The first such call turned the two other parts
  on, `content` included, while the default keeps `content` off. Now the other parts keep their defaults
- Unchanged: `RequestLogger::log()` still writes the request body when the parts it gets turn `content` on. `RestApi`
  turns it on only through a subclass that sets `content` in `$requestLoggingParts`
### Changed
- The unused Travis CI configuration is removed; tests run on GitHub Actions

## 5.3.0
### Added
- Support for Symfony 7.4
### Changed
- The services are defined in `PayseraRestExtension` instead of `Resources/config/services.xml` and the two files it
  imported, which are removed, so Symfony 7.4 no longer reports that the XML configuration format is deprecated. The
  service ids, classes, arguments, method calls, tags and visibility are unchanged
- **BREAKING** for subclasses that override `Configuration::getConfigTreeBuilder()`: it declares `: TreeBuilder`, which
  Symfony 7 requires, so the override must declare it too
- **BREAKING** for subclasses of `PayseraRestExtension` that call `addAnnotatedClassesToCompile()` or
  `getAnnotatedClassesToCompile()`: the extension extends `Symfony\Component\DependencyInjection\Extension\Extension`
  instead of HttpKernel's `Extension`, which is internal since Symfony 7.1 and is the only one of the two that has those
  methods; Symfony has deprecated both, so drop the calls
### Removed
- `doctrine/orm` from `require`: the bundle never used it. An application that uses Doctrine ORM requires it itself
### Fixed
- `DefaultCacheStrategy::__construct()` and `ValidatorAwareDenormalizer::validate()` declare their nullable parameters
  explicitly, so PHP 8.4 no longer reports them as implicitly nullable
- `ValidatorAwareDenormalizer::validate()` validates the groups it is given. It passed `$groups` to the validator as
  constraints, so a list of group names failed with a `TypeError` and a list of constraint objects was applied as
  constraints. Now group names select those groups and constraint objects are rejected. An empty list validates nothing
  and a call without groups validates the Default group, as before

## 5.2.0
### Added
- Support for Symfony 6.x
- Dropped support for Symfony 4.0 - 4.3
- CI adjustments and fixes
- Fixed nullable type deprecation for PHP 8.4
- Updated PHPUnit version

## 5.1.1
### Added
- Support for PHP >=7.4
- Support for Symfony 5.X
### Removed
- Support for Symfony 3.X

## 5.1.0
### Added
- Dockerfiles
- gitignore for `.phpunit.result.cache`
- Requirement for `doctrine/persistence` as there direct requirement in code at `RepositoryAwareEntityResolver`
- Test for `RepositoryAwareEntityResolver`
### Changed
- Readme
- `php:^7.1` => `php:^7.4`
### Removed
- `phpunit` setting that `phpunit` does not recognize
## 5.0.4
### Added
- Added support for PHP 8.0

## 5.0.3
### Fixed
- Fix deprecation notices for Symfony 4 - if method exists use `TreeBuilder->getRootNode()` instead of `TreeBuilder->root()`.

## 5.0.2
### Fixed
- `paysera_rest.normalizer.items_result` marked as `public`

## 5.0.1
### Added
- marked all services as `public`

## 5.0.0
### Changed
- `ApiManager` is now lazy-loaded and REST related request checking is moved to other services
### Removed
- Removed `ApiManager::addApiByUriPattern`, `ApiManager::addApiByKey` methods. Now compiler pass uses `RestApiRegistry::addApiByKey`,
`RestApiRegistry::addApiByUriPattern` methods for registering API's.
- Removed `ApiManager::getApiKeyForRequest`, now `RequestApiKeyResolver` is responsible for providing api keys.
- Removed `ApiManager::getApiForRequest`. Now `RequestApiResolver` is responsible for providing API's based on request.
- Removed `ApiManager::isRestRequest`, instead `RestListener` uses private `RestListener::isRestRequest` method.

## 4.4.1
### Fixed
Made service `paysera_rest.service.property_path_converter.camel_case_to_snake_case` public as it is being retrieved directly from the container.

## 4.4.0

### Changed
- Dropped support for PHP 5, Symfony 2
- Now requiring Symfony components individually, rather than requiring package `symfony/symfony`
- Updated PHPUnit and mockery/mockery
- Removed usage of use deprecated `Symfony\Component\Security\Core\Role\RoleHierarchyInterface`, now using `Symfony\Component\Security\Core\Role\RoleHierarchy`.

### Fixed
- Code style fixes

## 4.3.0
### Added
- `Paysera\Bundle\RestBundle\ApiManager::createErrorFromException()` - checks if exception contains status code *400* and creates `ApiException::InvalidRequest` error

## 4.2.2
### Fixed
- `Paysera\Bundle\RestBundle\Listener\RestListener::onKernelException()` increased listener priority to `10`. Since Symfony 3.3 the priority of `ExceptionListener::onKernelException` was changed to `1`.

## 4.2.1
### Changed
- `\Paysera\Bundle\RestBundle\RestApi::getValidationGroups()` no longer returns `null` if `\Paysera\Bundle\RestBundle\RestApi::$globalValidationGroups` is empty.

## 4.2.0
### Added
- New optional bundle configuration parameter `locales`

### Changed
- `\Symfony\Component\HttpFoundation\Request::getLocale` now can return preferred locale from the `Accept-Language` header, which resolves from the `locales` parameter in the bundle configuration

## 4.1.1
### Added
- Moved `Paysera\Bundle\RestBundle\Listener\RestListener::onKernelException` logging to service `Paysera\Bundle\RestBundle\Service\ExceptionLogger`

## 4.0.0
###  Changed
- `Paysera\Bundle\RestBundle\RestApi` property `propertyPathConverter` now has default value set to `CamelCaseToSnakeCaseConverter`

## 3.0.0
### Changed
- `Paysera\Bundle\RestBundle\Entity\Error` all properties are now private instead of protected
- `Paysera\Bundle\RestBundle\Exception\ApiException` all properties are private instead of protected
- `Paysera\Bundle\RestBundle\Exception\ApiException` 7th construct argument now is `violation` of type `Violation[]` instead of `codes` of type `string[]`
- 400 error response will no longer contain `errors` property instead if `error_properties_codes` property
### Removed
- `Paysera\Bundle\RestBundle\Entity\Error` removed `errorCodes` property and related getters/setters
- `Paysera\Bundle\RestBundle\Entity\Error` removed `toArray` method
- `Paysera\Bundle\RestBundle\Exception\ApiException` removed property getter and setter of `codes` property

## 2.1.0
### Changed
- `_format` route attribute is no longer used to detect Request or Response format.
`Content-Type` or `Accept` headers should be used accordingly.

## 2.0.3
### Deprecated
- Deprecated `_format` route attribute. In future releases request format will be always taken from `Content-Type` header.

## 2.0.0
### Changed
- Update factory service syntax
