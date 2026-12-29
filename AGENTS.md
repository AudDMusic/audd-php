# AGENTS.md

This repository is the official PHP SDK for the AudD music recognition API, published on Packagist as `audd/audd` (namespace `AudD\`, PHP 8.1+). It wraps the HTTP API (`https://api.audd.io/`, `https://enterprise.audd.io/`): recognition, enterprise recognition of long files, streams and longpoll, custom catalog uploads.

## Layout

- `src/AudD.php`: the client (`recognize`, `recognizeEnterprise`, the `streams`, `customCatalog` and `advanced` namespaces)
- `src/Models/`: response models; `src/Errors/`: the `AudDException` hierarchy and `ErrorMapping.php`
- `src/Streams.php`, `LongpollConsumer.php`, `LongpollPoll.php`: streams, stored plays and airplay reports, longpoll
- `src/CustomCatalog.php`, `Advanced.php`, `Helpers.php`, `AudDEvent.php`: custom catalog, the `advanced` namespace, helpers, `onEvent`
- `src/Internal/`: transport (`HttpClient.php`, `ResponseDecoder.php`), retries (`Retry.php`, `RetryClass.php`), source handling
- `src/Version.php`: `Version::VERSION`
- `tests/Unit/`: offline PHPUnit tests (HTTP mocked through Guzzle's `MockHandler`, see `MockHttp.php`)
- `tests/Contract/`: response parsing checked against fixtures from AudDMusic/audd-openapi
- `tests/Integration/`: live API tests
- `examples/`: runnable scripts

## Commands

What CI runs (`.github/workflows/ci.yml`, PHP 8.1 to 8.4, each with Guzzle 7 and Guzzle 8; PHPStan on 8.3):

```sh
composer update --prefer-dist --no-progress --with "guzzlehttp/guzzle:^8"
composer stan
composer test
```

`composer stan` is PHPStan level 8 on `src/` (`phpstan.neon.dist`); `composer test` is the PHPUnit `unit` suite. `composer.json` also defines `composer cs` (php-cs-fixer dry run), which CI doesn't run.

Contract tests (`.github/workflows/contract.yml`) need a checkout of https://github.com/AudDMusic/audd-openapi:

```sh
AUDD_OPENAPI_FIXTURES=../audd-openapi/fixtures composer test-contract
```

## Tests and the live API

- Tests must not call the live API. Mock HTTP with the helpers in `tests/Unit/MockHttp.php`.
- `tests/Integration/` sends real requests to `https://api.audd.io/` when `AUDD_API_TOKEN` is set; `composer test-all` includes it. Use `composer test`.
- Never put a real API token in code, tests, fixtures or docs. Use `your-api-token`.

## Conventions a change must keep

- A successful response never throws or warns because a field is missing or has an unexpected type: a convertible value is coerced, anything else becomes `null` and the rest of the result survives. Exceptions come only from `status: error` responses, undecodable JSON, transport failures and invalid caller input. `tests/Unit/ResponseToleranceTest.php` and `ScalarCoercionTest.php` cover this; extend them when you add a field.
- `recognize()` returns `null` when the request succeeded and no song matched. That is not an error.
- Class names use `AudD` casing (`AudD`, `AudDException`, `AudDEvent`), never `Audd`.
- Every model keeps `extras` for server fields outside the typed surface; methods take `extra_parameters` for form fields the typed arguments don't cover.
- Retries follow the classes in the README's Configuration section; `customCatalog->add` is never retried automatically.
- The API token is never written to a log record, and `onEvent` events never carry it or the request bytes.
- README.md is the full reference. Update it when the public API changes.
- Pushing a `v*` tag runs `.github/workflows/release.yml`, which runs the tests and notifies Packagist. Don't tag unless asked.

## Using this SDK in another project

```sh
composer require audd/audd
```

From the README:

```php
use AudD\AudD;

$audd = new AudD('your-api-token');
$result = $audd->recognize('https://audd.tech/example.mp3');
if ($result !== null) {
    echo $result->artist . ' — ' . $result->title;
}
```

- `new AudD()` with no token reads `AUDD_API_TOKEN`. Get a token at https://dashboard.audd.io.
- For long files (full songs, videos, broadcasts, DJ sets) use the enterprise endpoint. It counts one request per 12 seconds of audio, so always pass `limit` while developing:

  ```php
  $matches = $audd->recognizeEnterprise('/path/to/broadcast.mp3', limit: 1);
  ```

- Full docs: https://docs.audd.io/sdks/php (markdown: https://docs.audd.io/sdks/php.md). Guide for agents adding AudD to a project: https://docs.audd.io/AGENTS.md
