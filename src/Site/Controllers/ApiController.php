<?php

namespace Atwx\SilverGateApi\Site\Controllers;

use Atwx\SilverGateApi\Exceptions\ApiException;
use Atwx\SilverGateApi\Site\Services\AccessPolicy;
use Atwx\SilverGateApi\Site\Services\AuthContext;
use Atwx\SilverGateApi\Site\Services\AuthService;
use Atwx\SilverGateApi\Site\Services\FileService;
use Atwx\SilverGateApi\Site\Services\RecordService;
use Atwx\SilverGateApi\Site\Services\SchemaService;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

/**
 * JSON endpoint for SilverGate managed sites.
 *
 *   POST /_silvergateapi/<action>   with a JSON body
 *   GET  /_silvergateapi/ping       for a cheap reachability check
 *
 * Every request carries its own short lived JWT in the Authorization header;
 * nothing is kept in a session between calls.
 */
class ApiController extends Controller
{
    private static string $url_segment = '_silvergateapi';

    private static array $allowed_actions = [
        'index',
        'handleApiAction',
    ];

    private static array $url_handlers = [
        '' => 'index',
        '$Action' => 'handleApiAction',
    ];

    /**
     * Actions and whether they change anything. Writes are additionally gated
     * by the token scope and the model's own permission checks.
     */
    private const ACTIONS = [
        'ping' => false,
        'classes' => false,
        'schema' => false,
        'query' => false,
        'get' => false,
        'create' => true,
        'update' => true,
        'delete' => true,
        'publish' => true,
        'unpublish' => true,
        'upload' => true,
    ];

    protected function init(): void
    {
        parent::init();
        $this->getResponse()->addHeader('Content-Type', 'application/json; charset=utf-8');
        // Nothing here should ever be cached or indexed.
        $this->getResponse()->addHeader('Cache-Control', 'no-store');
        $this->getResponse()->addHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function index(HTTPRequest $request): HTTPResponse
    {
        return $this->handleApiAction($request);
    }

    public function handleApiAction(HTTPRequest $request): HTTPResponse
    {
        $action = strtolower((string) ($request->param('Action') ?: 'ping'));

        try {
            if (!array_key_exists($action, self::ACTIONS)) {
                throw new ApiException(sprintf('Unknown action "%s".', $action), 404);
            }

            if (self::ACTIONS[$action] && !$request->isPOST()) {
                throw new ApiException(sprintf('Action "%s" must be sent as POST.', $action), 405);
            }

            $context = AuthService::singleton()->authenticate($request);

            if (!$context->allowsAction($action)) {
                throw new ApiException(sprintf('This token may not call "%s".', $action), 403);
            }

            $payload = $this->readPayload($request);

            $locale = $this->optionalString($payload, 'locale');
            $result = $locale === null
                ? $this->dispatch($action, $payload, $context)
                : $this->inLocale($locale, fn () => $this->dispatch($action, $payload, $context));

            return $this->respond($result);
        } catch (ApiException $e) {
            return $this->respond(['error' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            // Never leak internals to a caller; the site's own logger still sees it.
            Injector::inst()->get(\Psr\Log\LoggerInterface::class)->error(
                'SilverGate API failure: ' . $e->getMessage(),
                ['exception' => $e]
            );

            $error = ['error' => 'Internal error.'];

            // On a dev site the detail is worth far more than the secrecy.
            if (Director::isDev()) {
                $error['detail'] = $e->getMessage();
                $error['at'] = $e->getFile() . ':' . $e->getLine();
            }

            return $this->respond($error, 500);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function dispatch(string $action, array $payload, AuthContext $context): array
    {
        $policy = AccessPolicy::singleton();
        $schema = SchemaService::singleton();
        $records = RecordService::singleton();

        return match ($action) {
            'ping' => [
                'ok' => true,
                'module' => 'atwx/silverstripe-gate-api',
                'member' => $context->getMember()->Email,
                'scope' => $context->getScope(),
                'classes' => $context->getClasses(),
                'locales' => $this->listLocales(),
            ],

            'classes' => [
                'classes' => $schema->listClasses($context, $this->optionalString($payload, 'search')),
            ],

            'schema' => $this->describeLocalisation($schema->describe(
                $policy->resolveClass($this->requireString($payload, 'class'), $context)
            )),

            'query' => $records->query(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $context,
                (array) ($payload['filter'] ?? []),
                $this->optionalString($payload, 'sort'),
                (int) ($payload['limit'] ?? 20),
                (int) ($payload['offset'] ?? 0),
                $this->optionalString($payload, 'stage')
            ),

            'get' => $records->get(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $this->requireId($payload),
                $context,
                $this->optionalString($payload, 'stage')
            ),

            'create' => $records->create(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $this->requireFields($payload),
                $context
            ),

            'update' => $records->update(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $this->requireId($payload),
                $this->requireFields($payload),
                $context
            ),

            'delete' => $records->delete(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $this->requireId($payload),
                $context
            ),

            'publish' => $records->publish(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $this->requireId($payload),
                $context
            ),

            'unpublish' => $records->unpublish(
                $policy->resolveClass($this->requireString($payload, 'class'), $context),
                $this->requireId($payload),
                $context
            ),

            'upload' => FileService::singleton()->upload(
                $this->requireUploadedFile($payload),
                $context,
                $this->optionalString($payload, 'folder'),
                $this->optionalString($payload, 'filename'),
                $this->optionalString($payload, 'title'),
                filter_var($payload['publish'] ?? true, FILTER_VALIDATE_BOOL)
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Runs a call in a Fluent locale, so reads return and writes store the
     * localised field values of that locale.
     *
     * @param callable(): array<string, mixed> $callback
     * @return array<string, mixed>
     */
    protected function inLocale(string $locale, callable $callback): array
    {
        if (!class_exists(FluentState::class)) {
            throw new ApiException('This site has no Fluent installed, so "locale" is not supported.', 400);
        }

        if (!Locale::getByLocale($locale)) {
            throw new ApiException(sprintf(
                'Unknown locale "%s". Available: %s.',
                $locale,
                implode(', ', array_column($this->listLocales() ?? [], 'locale'))
            ), 400);
        }

        $result = FluentState::singleton()->withState(function (FluentState $state) use ($locale, $callback) {
            $state->setLocale($locale);
            // Behave like the CMS: records not yet localised stay reachable (with
            // fallback values), so they can be translated.
            $state->setIsFrontend(false);

            return $callback();
        });

        return ['locale' => $locale] + $result;
    }

    /**
     * Adds the site's locales and the class's localised fields to a schema,
     * so a caller knows which fields differ per locale.
     *
     * @param array<string, mixed> $description
     * @return array<string, mixed>
     */
    protected function describeLocalisation(array $description): array
    {
        $singleton = singleton($description['class']);

        if (!$singleton->hasMethod('getLocalisedTables')) {
            return $description;
        }

        $description['locales'] = $this->listLocales();
        $description['localisedFields'] = array_values(array_unique(
            array_merge([], ...array_values($singleton->getLocalisedTables()))
        ));

        return $description;
    }

    /**
     * The Fluent locales of the site, or null without Fluent.
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function listLocales(): ?array
    {
        if (!class_exists(Locale::class)) {
            return null;
        }

        $default = Locale::getDefault();
        $locales = [];

        foreach (Locale::getLocales() as $locale) {
            $locales[] = [
                'locale' => $locale->Locale,
                'title' => $locale->Title,
                'urlSegment' => $locale->getURLSegment(),
                'default' => $default && $default->Locale === $locale->Locale,
            ];
        }

        return $locales;
    }

    protected function readPayload(HTTPRequest $request): array
    {
        // Multipart uploads carry their fields and the file as POST vars.
        if ($request->postVars()) {
            return array_merge($request->getVars(), $request->postVars());
        }

        $body = trim((string) $request->getBody());

        if ($body === '') {
            return $request->getVars();
        }

        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            throw new ApiException('Request body must be a JSON object.', 400);
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function respond(array $data, int $statusCode = 200): HTTPResponse
    {
        $response = $this->getResponse();
        $response->setStatusCode($statusCode);
        $response->setBody(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function requireString(array $payload, string $key): string
    {
        $value = trim((string) ($payload[$key] ?? ''));

        if ($value === '') {
            throw new ApiException(sprintf('"%s" is required.', $key), 400);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function optionalString(array $payload, string $key): ?string
    {
        $value = trim((string) ($payload[$key] ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function requireId(array $payload): int
    {
        $id = (int) ($payload['id'] ?? 0);

        if ($id < 1) {
            throw new ApiException('"id" is required.', 400);
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function requireFields(array $payload): array
    {
        $fields = $payload['fields'] ?? null;

        if (!is_array($fields) || !$fields) {
            throw new ApiException('"fields" must be a non-empty object.', 400);
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> The PHP upload array for the "file" field.
     */
    protected function requireUploadedFile(array $payload): array
    {
        $file = $payload['file'] ?? null;

        if (!is_array($file) || !isset($file['tmp_name'], $file['error'])) {
            // PHP drops the whole body when it exceeds post_max_size, which
            // looks exactly like a request without a file.
            throw new ApiException(sprintf(
                'Send the file as multipart/form-data in a field named "file" '
                . '(this site accepts up to post_max_size %s, upload_max_filesize %s).',
                ini_get('post_max_size'),
                ini_get('upload_max_filesize')
            ), 400);
        }

        return $file;
    }
}
