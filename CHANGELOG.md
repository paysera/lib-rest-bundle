# Change Log

## 4.5.0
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
- `method_not_allowed` is configured by default with the status code 405 and the message "Provided method not allowed
  for this url", so an `ApiException` with this code and no status code gives 405 instead of 400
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

## 4.4.3
### Security
- An API registered with `uri_pattern` is now matched against the path info decoded once, the path Symfony's router
  matches. A path with a percent-encoded character, such as `/pri%76ate/` or `%2F`, still reached the controller but
  matched no API, or the wrong one of several, so the security strategy, mappers and error handling of the right API
  were skipped. All patterns, in registration order, are tried against the path decoded except for `%0A` (`.` does not
  match a newline); only when none matches, against the fully decoded path; and only then against the raw path. A
  request that matched an API before still matches one, but it can now be a different one. APIs registered with
  `api_key` are not affected. Check these patterns when upgrading:
  - a pattern that contains an encoded character, such as `%20`, normally matches only the raw path, so any pattern that
    matches the decoded path wins over it, even one registered later. Write such a pattern with the decoded character
  - a pattern that does not allow some character, for example with `\S` or `[^/]`, no longer matches a path where that
    character is encoded if another pattern matches the decoded path, even one registered later
  - a pattern with the `u` modifier does not match a decoded path that is not valid UTF-8. Such a request gets the API
    of another pattern that matches the decoded path, or of the first pattern that matches the raw path. If there is
    none, it gets no API, and no security strategy is checked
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
- The "Invalid data exception caught" notice record of `RestListener` holds only the names of the invalid properties,
  under `invalid properties`, instead of their validation messages. A message can quote another submitted field, such
  as the compared value of `EqualTo` with `propertyPath`. The names carry no array keys or indexes: each keeps only
  the part before the first `[` and the part after the last `]`, so a key that itself contains brackets is dropped
  too. `[jane@example.com].email` and `children[0].iban` are logged as `email` and `children.iban`, each name once.
  Inside nested collections the middle names are dropped as well: `parents[0].children[0].iban` is logged as
  `parents.iban`
- Unchanged: the `ExceptionLogger` record still carries the exception message, with the exception in its context. The
  message can be a validation message: `ValidatorAwareDenormalizer` uses the first violation message as the exception
  message. An application must not put a request credential into an exception message or a validation message
- Unchanged: `RequestLogger::log()` still writes the request body when the parts it gets turn `content` on. `RestApi`
  turns it on only through a subclass that sets `content` in `$requestLoggingParts`

## 4.4.2
### Security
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
  its message. Its context still holds the invalid properties
- `ExceptionLogger` is unchanged: its record still carries the exception message, with the exception in its context.
  An application must not put a request credential into an exception message
### Changed
- Tests run on GitHub Actions for PHP 7.0, 7.1 and 7.4. The unused Travis CI configuration is removed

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
