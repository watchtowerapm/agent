<?php

namespace Watchtower\Laravel;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyForgetFailed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWriteFailed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Queue;
use Illuminate\Routing\Events\PreparingResponse;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Laravel\Octane\Events\RequestReceived;
use Livewire\Livewire;
use Livewire\LivewireManager;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid as BaseUuid;
use Throwable;
use Watchtower\Laravel\Console\AgentCommand;
use Watchtower\Laravel\Console\DeployCommand;
use Watchtower\Laravel\Facades\Watchtower;
use Watchtower\Laravel\Factories\Logger;
use Watchtower\Laravel\Hooks\ArtisanStartingListener;
use Watchtower\Laravel\Hooks\CacheEventListener;
use Watchtower\Laravel\Hooks\CommandBootedHandler;
use Watchtower\Laravel\Hooks\CommandStartingListener;
use Watchtower\Laravel\Hooks\ContextDehydratingHandler;
use Watchtower\Laravel\Hooks\CreateQueuePayloadHandler;
use Watchtower\Laravel\Hooks\ExceptionHandlerResolvedHandler;
use Watchtower\Laravel\Hooks\GlobalMiddleware;
use Watchtower\Laravel\Hooks\HttpClientFactoryResolvedHandler;
use Watchtower\Laravel\Hooks\HttpKernelResolvedHandler;
use Watchtower\Laravel\Hooks\LivewireListener;
use Watchtower\Laravel\Hooks\LogoutListener;
use Watchtower\Laravel\Hooks\MailListener;
use Watchtower\Laravel\Hooks\NotificationListener;
use Watchtower\Laravel\Hooks\OctaneListener;
use Watchtower\Laravel\Hooks\PolyfillContextDehydration;
use Watchtower\Laravel\Hooks\PolyfillContextHydration;
use Watchtower\Laravel\Hooks\PreparingResponseListener;
use Watchtower\Laravel\Hooks\QueryExecutedListener;
use Watchtower\Laravel\Hooks\QueuedJobListener;
use Watchtower\Laravel\Hooks\RequestBootedHandler;
use Watchtower\Laravel\Hooks\RequestHandledListener;
use Watchtower\Laravel\Hooks\ResponsePreparedListener;
use Watchtower\Laravel\Hooks\RouteMatchedListener;
use Watchtower\Laravel\Hooks\RouteMiddleware;
use Watchtower\Laravel\Hooks\TerminatingListener;
use Watchtower\Laravel\Http\Middleware\Sample;
use Watchtower\Laravel\Records\CacheEvent;
use Watchtower\Laravel\Records\Command;
use Watchtower\Laravel\Records\Exception;
use Watchtower\Laravel\Records\JobAttempt;
use Watchtower\Laravel\Records\Mail;
use Watchtower\Laravel\Records\Notification;
use Watchtower\Laravel\Records\OutgoingRequest;
use Watchtower\Laravel\Records\Query;
use Watchtower\Laravel\Records\QueuedJob;
use Watchtower\Laravel\Records\Request;
use Watchtower\Laravel\State\CommandState;
use Watchtower\Laravel\State\RequestState;
use Watchtower\Laravel\Support\TraceParent;
use Watchtower\Laravel\Support\Uuid;
use Watchtower\Laravel\Transport\Mac;

use function class_exists;
use function defined;
use function dirname;
use function file_get_contents;
use function gethostname;
use function hash;
use function microtime;
use function rtrim;
use function substr;

/**
 * @internal
 */
final class WatchtowerServiceProvider extends ServiceProvider
{
    /**
     * @var Core<RequestState|CommandState>
     */
    private Core $core;

    private float $timestamp;

    private bool $isRequest;

    private Repository $config;

    /**
     * @var array{
     *     enabled?: bool,
     *     sampling?: array{
     *        requests?: float,
     *        commands?: float,
     *        exceptions?: float,
     *        scheduled_tasks?: float,
     *     },
     *     filtering?: array{
     *         ignore_cache_events?: bool,
     *         ignore_mail?: bool,
     *         ignore_notifications?: bool,
     *         ignore_outgoing_requests?: bool,
     *         ignore_queries?: bool,
     *         log_level?: LogLevel::*,
     *     },
     *     token?: string,
     *     deployment?: string,
     *     server?: string,
     *     ingest?: array{ uri?: string, timeout?: float|int, connection_timeout?: float|int, event_buffer?: int },
     *     capture_exception_source_code?: bool,
     *     capture_request_payload?: bool,
     *     redact_payload_fields?: string[],
     *     redact_headers?: string[],
     *     trace_header?: bool,
     *  }
     */
    private array $watchtowerConfig;

    private ?Throwable $registerException = null;

    private static ?string $initialTrace = null;

    private static ?string $initialId = null;

    public function register(): void
    {
        try {
            $this->captureTimestamp();
            Compatibility::boot($this->app);
            $this->captureExecutionType();
            $this->registerAndCaptureConfig();
            $this->registerBindings();
            $this->registerBladeDirective();

            if (! $this->core->enabled()) {
                return;
            }

            $this->registerHooks();
        } catch (Throwable $e) {
            $this->registerException = $e;
        }
    }

    public function boot(): void
    {
        try {
            if ($this->registerException) {
                $this->handleAndClearRegisterException();

                return;
            }

            if ($this->app->runningInConsole()) {
                $this->registerPublications();
                $this->registerCommands();
            }
        } catch (Throwable $e) {
            Watchtower::unrecoverableExceptionOccurred($e);
        }
    }

    private function captureTimestamp(): void
    {
        $this->timestamp = match (true) {
            defined('LARAVEL_START') => LARAVEL_START,
            default => $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true),
        };
    }

    private function captureExecutionType(): void
    {
        $this->isRequest = ! $this->app->runningInConsole() || Env::get('WATCHTOWER_FORCE_REQUEST');
    }

    private function registerAndCaptureConfig(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/watchtower.php', 'watchtower');

        $this->config = $this->app->make(Repository::class);

        $this->watchtowerConfig = $this->config->get('watchtower') ?? []; // @phpstan-ignore assign.propertyType

        // Sampling and filters chosen in the panel, written by the agent, win over the app's own.
        $this->watchtowerConfig = RemoteSettings::merge($this->watchtowerConfig, RemoteSettings::path($this->app)); // @phpstan-ignore assign.propertyType, argument.type
    }

    private function registerBindings(): void
    {
        $this->registerLogger();
        $this->registerMiddleware();
        $this->registerAgentCommand();
        $this->registerDeployCommand();
        $this->buildAndRegisterCore();
    }

    /**
     * `@watchtower` in a layout's <head> prints the browser script, whether or not the agent is on.
     */
    private function registerBladeDirective(): void
    {
        $this->callAfterResolving(BladeCompiler::class, static function (BladeCompiler $blade): void {
            $blade->directive('watchtower', static fn (): string => '<?php echo \\'.BrowserScript::class.'::render(); ?>');
        });
    }

    private function registerLogger(): void
    {
        if (! $this->config->has('logging.channels.watchtower')) {
            $this->config->set('logging.channels.watchtower', [
                'driver' => 'custom',
                'via' => Logger::class,
                'level' => $this->watchtowerConfig['filtering']['log_level'] ?? 'debug',
            ]);
        }

        $this->app->singleton(Logger::class, fn () => new Logger($this->core));
    }

    private function registerMiddleware(): void
    {
        $this->app->singleton(RouteMiddleware::class, fn () => new RouteMiddleware($this->core)); // @phpstan-ignore argument.type

        $this->app->scoped(GlobalMiddleware::class, fn () => new GlobalMiddleware($this->core)); // @phpstan-ignore argument.type

        $this->app->singleton(Sample::class, fn () => new Sample($this->core)); // @phpstan-ignore argument.type
    }

    private function registerAgentCommand(): void
    {
        $this->app->singleton(AgentCommand::class, fn () => new AgentCommand(
            token: $this->watchtowerConfig['token'] ?? null,
            server: $this->watchtowerConfig['server'] ?? (string) gethostname(),
            ingestUri: $this->watchtowerConfig['ingest']['uri'] ?? null,
        ));
    }

    private function registerDeployCommand(): void
    {
        $this->app->singleton(DeployCommand::class, fn () => new DeployCommand(
            token: $this->watchtowerConfig['token'] ?? null,
        ));
    }

    private function buildAndRegisterCore(): void
    {
        $clock = new Clock;
        $uuid = new Uuid(static fn () => BaseUuid::uuid4()->toString());
        $traceHeader = (bool) ($this->watchtowerConfig['trace_header'] ?? true);
        // Under Octane, `Core::prepareForRequest()` does the same for each request.
        $trace = self::$initialTrace ??= ($this->isRequest && $traceHeader ? TraceParent::trace($_SERVER['HTTP_TRACEPARENT'] ?? null) : null)
            ?? ($this->isRequest && Compatibility::$isLaravelCloud
                ? ($_SERVER['HTTP_CLOUD_REQUEST_ID'] ?? $uuid->make())
                : $uuid->make());
        // A request's trace can come from outside, so it always has an ID of its own.
        $id = self::$initialId ??= $this->isRequest ? $uuid->make() : $trace;
        $executionState = $this->executionState($trace, $id);
        $tokenHash = substr(hash('xxh128', $this->watchtowerConfig['token'] ?? ''), 0, 7);

        $this->app->instance(Core::class, $this->core = new Core(
            ingest: new Ingest(
                transmitTo: $this->watchtowerConfig['ingest']['uri'] ?? '127.0.0.1:2407',
                connectionTimeout: $this->watchtowerConfig['ingest']['connection_timeout'] ?? 0.5,
                timeout: $this->watchtowerConfig['ingest']['timeout'] ?? 0.5,
                streamFactory: new SocketStreamFactory,
                buffer: new RecordsBuffer(
                    length: $this->watchtowerConfig['ingest']['event_buffer'] ?? 500,
                ),
                tokenHash: $tokenHash,
                events: $this->app->make(Dispatcher::class),
                agentVersion: rtrim((string) @file_get_contents(dirname(__DIR__).'/version.txt')) ?: '0.0.0',
                key: Mac::key($this->watchtowerConfig['token'] ?? ''),
            ),
            sensor: new SensorManager(
                executionState: $executionState,
                clock: $clock = new Clock,
                location: new Location(
                    basePath: $this->app->basePath(),
                    publicPath: $this->app->publicPath(),
                ),
                captureExceptionSourceCode: (bool) ($this->watchtowerConfig['capture_exception_source_code'] ?? true),
                captureRequestPayload: (bool) ($this->watchtowerConfig['capture_request_payload'] ?? false),
                redactPayloadFields: $this->watchtowerConfig['redact_payload_fields'] ?? ['_token', 'password', 'password_confirmation', 'current_password'],
                redactHeaders: $this->watchtowerConfig['redact_headers'] ?? ['Authorization', 'Cookie', 'Proxy-Authorization', 'X-CSRF-TOKEN', 'X-XSRF-TOKEN'],
                container: $this->app,
            ),
            executionState: $executionState,
            clock: $clock,
            uuid: $uuid,
            config: [
                'enabled' => $this->watchtowerConfig['enabled'] ?? true,
                'trace_header' => $traceHeader,
                'sampling' => [
                    'requests' => $this->watchtowerConfig['sampling']['requests'] ?? 1.0,
                    'commands' => $this->watchtowerConfig['sampling']['commands'] ?? 1.0,
                    'exceptions' => $this->watchtowerConfig['sampling']['exceptions'] ?? 1.0,
                    'scheduled_tasks' => $this->watchtowerConfig['sampling']['scheduled_tasks'] ?? 1.0,
                ],
                'filtering' => [
                    'ignore_cache_events' => (bool) ($this->watchtowerConfig['filtering']['ignore_cache_events'] ?? false),
                    'ignore_mail' => (bool) ($this->watchtowerConfig['filtering']['ignore_mail'] ?? false),
                    'ignore_notifications' => (bool) ($this->watchtowerConfig['filtering']['ignore_notifications'] ?? false),
                    'ignore_outgoing_requests' => (bool) ($this->watchtowerConfig['filtering']['ignore_outgoing_requests'] ?? false),
                    'ignore_queries' => (bool) ($this->watchtowerConfig['filtering']['ignore_queries'] ?? false),
                ],
            ],
        ));
    }

    private function handleAndClearRegisterException(): void
    {
        Watchtower::unrecoverableExceptionOccurred($this->registerException); // @phpstan-ignore argument.type

        $this->registerException = null;
    }

    private function registerPublications(): void
    {
        $this->publishes([
            __DIR__.'/../config/watchtower.php' => $this->app->configPath('watchtower.php'),
        ], ['watchtower', 'watchtower-config']);
    }

    private function registerCommands(): void
    {
        $this->commands([
            AgentCommand::class,
            Console\StatusCommand::class,
            DeployCommand::class,
        ]);
    }

    private function registerHooks(): void
    {
        $core = $this->core;

        /** @var Dispatcher */
        $events = $this->app->make(Dispatcher::class);

        //
        // -------------------------------------------------------------------------
        // Sensor hooks
        // --------------------------------------------------------------------------
        //

        /**
         * @see Query
         */
        $events->listen(QueryExecuted::class, (new QueryExecutedListener($core))(...));

        /**
         * @see Exception
         */
        $this->callAfterResolving(ExceptionHandler::class, (new ExceptionHandlerResolvedHandler($core))(...));

        /**
         * @see QueuedJob
         */
        $events->listen([JobQueueing::class, JobQueued::class], (new QueuedJobListener($core))(...));

        /**
         * @see Notification
         */
        $events->listen([NotificationSending::class, NotificationSent::class], (new NotificationListener($core))(...));

        /**
         * @see Mail
         */
        $events->listen([MessageSending::class, MessageSent::class], (new MailListener($core))(...));

        /**
         * @see OutgoingRequest
         */
        $this->callAfterResolving(Http::class, (new HttpClientFactoryResolvedHandler($core))(...));

        /**
         * @see CacheEvent
         */
        $events->listen([
            RetrievingKey::class,
            RetrievingManyKeys::class,
            CacheHit::class,
            CacheMissed::class,
            WritingKey::class,
            WritingManyKeys::class,
            KeyWritten::class,
            KeyWriteFailed::class,
            ForgettingKey::class,
            KeyForgotten::class,
            KeyForgetFailed::class,
        ], (new CacheEventListener($core))(...));

        $events->listen(RequestReceived::class, (new OctaneListener($core))(...)); // @phpstan-ignore class.notFound

        Queue::createPayloadUsing(new CreateQueuePayloadHandler($core));

        if (Compatibility::$contextExists) {
            Context::dehydrating(new ContextDehydratingHandler($core));
        } else {
            Queue::createPayloadUsing(new PolyfillContextDehydration($core));
            $events->listen((new PolyfillContextHydration($core))(...));
        }

        //
        // -------------------------------------------------------------------------
        // Execution stage hooks
        // --------------------------------------------------------------------------
        //

        if ($this->isRequest) {
            /** @var Core<RequestState> $core */
            $this->registerRequestHooks($events, $core);
        } else {
            /** @var Core<CommandState> $core */
            $this->registerConsoleHooks($events, $core);
        }

        /** @var Core<RequestState|CommandState> $core */

        /**
         * @see ExecutionStage::Terminating
         */
        $events->listen(Terminating::class, (new TerminatingListener($core))(...));
    }

    /**
     * @param  Core<RequestState>  $core
     */
    private function registerRequestHooks(Dispatcher $events, Core $core): void
    {
        // TODO resolve the kernel inline rather than in the listener.

        /**
         * @see RequestState::$user
         *
         * TODO handle this on the queue
         */
        $events->listen(Logout::class, (new LogoutListener($core))(...));

        /**
         * @see ExecutionStage::BeforeMiddleware
         */
        $this->app->booted((new RequestBootedHandler($core))(...));

        /**
         * @see ExecutionStage::Action
         * @see ExecutionStage::Terminating
         */
        $events->listen(RouteMatched::class, (new RouteMatchedListener($core))(...));

        /**
         * @see ExecutionStage::Render
         */
        $events->listen(PreparingResponse::class, (new PreparingResponseListener($core))(...));

        /**
         * @see ExecutionStage::AfterMiddleware
         */
        $events->listen(ResponsePrepared::class, (new ResponsePreparedListener($core))(...));

        /**
         * @see ExecutionStage::Sending
         */
        $events->listen(RequestHandled::class, (new RequestHandledListener($core))(...));

        /**
         * @see ExecutionStage::End
         * @see Request
         * @see ExecutionStage::Terminating
         * @see Core::finishExecution()
         */
        $this->callAfterResolving(HttpKernelContract::class, (new HttpKernelResolvedHandler($core))(...));

        $this->registerLivewireHooks($core);
    }

    /**
     * @param  Core<CommandState>  $core
     */
    private function registerConsoleHooks(Dispatcher $events, Core $core): void
    {
        /** @var ConsoleKernelContract */
        $kernel = $this->app->make(ConsoleKernelContract::class);

        /**
         * @see CommandState::$artisan
         */
        $events->listen(ArtisanStarting::class, (new ArtisanStartingListener($core))(...));

        /**
         * @see ExecutionStage::Action
         */
        $this->app->booted((new CommandBootedHandler($core))(...));

        /**
         * @see CommandState::$name
         *
         * Commands...
         * @see ExecutionStage::Terminating
         * @see ExecutionStage::End
         * @see Command
         * @see Core::finishExecution()
         *
         * Jobs...
         * @see CommandState::$source
         * @see CommandState::flush()
         * @see CommandState::$timestamp
         * @see CommandState::$id
         * @see JobAttempt
         * @see Exception
         *
         * Scheduled tasks...
         * @see Core::finishExecution()
         */
        $events->listen(CommandStarting::class, (new CommandStartingListener($events, $core, $kernel))(...));
    }

    /**
     * @param  Core<RequestState>  $core
     */
    private function registerLivewireHooks(Core $core): void
    {
        if (! class_exists(Livewire::class)) {
            return;
        }

        $this->app->booted(static function ($app) use ($core) {
            if (! $app->bound(LivewireManager::class)) {
                return;
            }

            $listener = new LivewireListener($core);

            // Livewire 2
            Livewire::listen('component.hydrate.subsequent', $listener->componentHydrateSubsequent(...));

            // Livewire 3
            Livewire::listen('hydrate', $listener->hydrate(...));
        });
    }

    private function executionState(string $trace, string $id): RequestState|CommandState
    {
        Compatibility::addTraceIdToContext($trace);

        if ($this->isRequest) {
            return new RequestState(
                timestamp: $this->timestamp,
                trace: $trace,
                id: $id,
                currentExecutionStageStartedAtMicrotime: $this->timestamp,
                deploy: $this->watchtowerConfig['deployment'] ?? '',
                server: $this->watchtowerConfig['server'] ?? (string) gethostname(),
                user: $this->userProvider(),
            );
        } else {
            return new CommandState(
                timestamp: $this->timestamp,
                trace: new LazyValue(function () {
                    return (string) Compatibility::getTraceIdFromContext(function () { // @phpstan-ignore cast.string
                        $trace = $this->core->uuid->make();

                        Compatibility::addTraceIdToContext($trace);

                        return $trace;
                    });
                }),
                id: $id,
                currentExecutionStageStartedAtMicrotime: $this->timestamp,
                deploy: $this->watchtowerConfig['deployment'] ?? '',
                server: $this->watchtowerConfig['server'] ?? (string) gethostname(),
                user: $this->userProvider(),
            );
        }
    }

    private function userProvider(): UserProvider
    {
        /** @var AuthManager */
        $auth = $this->app->make(AuthManager::class);

        return new UserProvider(
            fn (callable $callback) => $this->core->ignore(static fn () => $callback($auth)),
            fn () => $this->core->userDetailsResolver,
            fn () => $this->core->report(...),
        );
    }

    public static function flushState(): void
    {
        self::$initialTrace = null;
        self::$initialId = null;
    }
}
