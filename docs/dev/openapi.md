# OpenAPI Spec

The Nextcloud app ships three committed **OpenAPI 3.1.0** spec files generated from PHP
annotations.

## Output files

| File | Scope | Description |
|------|-------|-------------|
| `openapi.json` | `default` | User-facing endpoints (no admin required) |
| `openapi-administration.json` | `administration` | Admin-only endpoints |
| `openapi-full.json` | all | Combined — both scopes merged |

## Regenerating

From `nextcloud-app/`:

```bash
make openapi
# or directly:
composer openapi
```

`composer openapi` runs the Nextcloud
[openapi-extractor](https://github.com/nextcloud-releases/openapi-extractor) with
`--openapi-version 3.1.0`, then `tools/openapi-3.1.php`. The extractor only changes the
version field: its schemas still use the OpenAPI 3.0 `nullable` keyword, which 3.1 removed
in favour of JSON Schema 2020-12. The script rewrites `nullable: true` as
`type: [T, "null"]` (or an `anyOf` with `{"type": "null"}`), and turns an empty
`components.schemas` into an object. The extractor also writes PHPDoc `mixed` as
`{"type": "object"}`, which accepts objects only. The script replaces each schema that is
exactly that with `{}`, the JSON Schema for any value. Only `mixed` produces it: `object`
and `stdClass` come out with `additionalProperties: true`, and a bare `array` is an
extractor error. So `array<string, mixed>` is a map whose values can be anything. Use a
`@psalm-type` shape where the value has a known structure. Running `vendor/bin/generate-spec` alone writes a 3.0.3
spec that CI rejects as out of date.

Commit all three output files together with any annotation changes.

## Annotating a new endpoint

### User endpoint (default scope)

```php
use OCP\AppFramework\Http\Attribute\OpenAPI;

#[OpenAPI]
public function myAction(string $param): JSONResponse {
    // ...
}
```

### Admin endpoint

```php
use OCP\AppFramework\Http\Attribute\OpenAPI;

#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
public function adminAction(string $param): JSONResponse {
    // ...
}
```

The scope only decides which spec file lists the route. Access is enforced by
Nextcloud's security middleware: a controller method **without**
`#[NoAdminRequired]` is admin-only. When a resource has a user side and an admin
side (the prompt library, project templates, sequences), give each its own route and
method (`/api/prompts` and `/api/admin/prompts`) rather than checking the role
inside one handler. The admin methods then carry no `#[NoAdminRequired]`, and a
unit test can assert that by reflection.

### Full annotation example

```php
/**
 * Short description of the action
 *
 * @param string $fileId The file ID to process
 * @return JSONResponse<Http::STATUS_OK, array{result: string}, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string}, array{}>
 *
 * 200: Success response with result
 * 400: Invalid input
 */
#[OpenAPI]
public function process(string $fileId): JSONResponse {
    // Implementation — no Http::STATUS_* constants needed here
    return new JSONResponse(['result' => $output]);
}
```

### Shared response shapes

When several endpoints return the same object, define it once as a Psalm type alias in
`lib/ResponseDefinitions.php` instead of repeating the `array{...}` in each `@return`:

```php
namespace OCA\AIquila;

/**
 * @psalm-type AIquilaFileNode = array{name: string, path: string, ...}
 */
class ResponseDefinitions {
}
```

The alias name must start with `AIquila` (the app namespace from `appinfo/info.xml`); the
extractor rejects any other prefix. It publishes the alias as a schema under
`components/schemas` with the prefix stripped (`AIquilaFileNode` becomes `FileNode`), and
endpoints that use it reference that schema.

Import the alias with `@psalm-import-type AIquilaFileNode from ResponseDefinitions` in the
class docblock. Use it both in the controller's `@return` and on the service method that
builds the array, so Psalm fails when the code and the spec drift apart.

### Rules

- **`#[OpenAPI]`** attribute controls which scope the endpoint appears in.
- **Typed parameters** — use PHP type hints; NC dependency injection resolves them from the request automatically.
- **Request headers** an endpoint reads are declared with `#[RequestHeader(name: '…', description: '…')]`, the name in lowercase, and read with that same name (`sequence#effective` reads `if-none-match` to answer `304`).
- **`@return` PHPDoc** — use the `JSONResponse<Http::STATUS_*, array{...}, array{}>` union form so the extractor can infer response schemas.
- **Queued work** answers `202` with the queued resource, and the resource says when to poll again (`pollIntervalSeconds` on `batch_run#show`, null once it has ended).
- **A limit in a 4xx** is named in the message and returned as `limit`, so a client can report it without parsing text (`batch_run#create`: `400` over the item cap, `429` over the hourly cap).
- **Status-code description lines** (`200: ...`, `400: ...`) are required for every response code below 500.
- **`Http::STATUS_*` constants** belong only in the PHPDoc `@return` — not in the method body (avoids needing an OCP import in unit tests).
- The `download()` method is intentionally excluded — it returns `DataDownloadResponse` (binary), which has no JSON schema.
- **Streamed downloads** declare `StreamTraversableResponse<Http::STATUS_OK, array{}>` in the `@return`, which the extractor documents as a binary body, and return `OCA\AIquila\Http\DownloadStreamResponse` at runtime (it drains PHP's output buffers so the body really streams). `usage_export#export` and `usage_export#adminExport` work this way: their parameters are checked first and answer `400`/`404` as JSON; once the file starts, the status is `200`.
- **Fixed value sets** are written as literal unions in the `@param` (`'csv'|'json' $format`) so the spec lists them as an `enum`. The PHP type stays `string`, so validate the value in the method anyway.
- **A diagnosis** answers `200` whatever it finds and reports the outcome in the body (`health#index`: `healthy` and one `status` per check), so a client can tell a failed check from a failed request. Its messages are fixed texts, never a configuration value or an exception.
- `messageStream()` is excluded with `#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]` for the same reason: its body is a server-sent event stream. Its non-streaming counterpart `message()` is the chat endpoint the spec documents — see [Streaming chat responses](streaming.md).

## CI enforcement

`.github/workflows/test.yml` regenerates the spec after every test run and fails the build if the committed files differ:

```
OpenAPI spec is out of date. Run 'make openapi' and commit the result.
```

If you see this error on a PR, run `make openapi` locally and push the updated spec files.
