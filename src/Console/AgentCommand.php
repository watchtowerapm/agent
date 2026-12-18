<?php

namespace Watchtower\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;
use Watchtower\Laravel\GracefulCliOutputExceptionHandler;
use Watchtower\Laravel\RemoteSettings;

use function config;
use function getenv;
use function in_array;
use function is_bool;
use function is_file;
use function is_numeric;
use function is_scalar;
use function strtolower;
use function trim;

/**
 * @internal
 */
#[AsCommand(name: 'watchtower:agent', description: 'Run the Watchtower agent.')]
final class AgentCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'watchtower:agent
        {--listen-on=}
        {--auth-connection-timeout=}
        {--auth-timeout=}
        {--ingest-connection-timeout=}
        {--ingest-timeout=}
        {--server=}
        {--silent : Do not output any message}';

    /**
     * @var string
     */
    protected $description = 'Run the Watchtower agent.';

    public function __construct(
        #[SensitiveParameter] private ?string $token,
        private ?string $server,
        private ?string $ingestUri,
    ) {
        parent::__construct();
    }

    public function handle(Application $app): void
    {
        try {
            $handler = $app->instance(
                ExceptionHandler::class,
                new GracefulCliOutputExceptionHandler($app->make(ExceptionHandler::class))
            );
        } catch (Throwable) {
            //
        }

        $this->exposeConfigToAgent();

        $refreshToken = $this->token;

        $listenOn = $this->option('listen-on') ?? $this->ingestUri;

        $authenticationConnectionTimeout = $this->option('auth-connection-timeout');

        $authenticationTimeout = $this->option('auth-timeout');

        $ingestConnectionTimeout = $this->option('ingest-connection-timeout');

        $ingestTimeout = $this->option('ingest-timeout');

        $server = $this->option('server') ?? $this->server;

        $silent = $this->option('silent') ?: null;

        $quiet = $this->option('quiet') ?: null;

        $verbose = $this->option('verbose') ?: null;

        // Where the panel's sampling settings go for the app to read at boot.
        $settingsPath = config('watchtower.remote_settings', true) ? RemoteSettings::path($app) : null;

        // The app's own sampling and filters (its .env, before the panel's are merged in), and
        // whether it takes the panel's at all: told to the panel at sign-in, so it can show them.
        $appSettings = $this->appSettings();

        $phar = __DIR__.'/../../agent/build/agent.phar';
        $source = __DIR__.'/../../agent/src/agent.php';
        require is_file($phar) ? $phar : $source;

        if (isset($handler)) {
            $handler->shuttingDown();
        }
    }

    /**
     * The app's own sampling and filters, as numbers and switches only.
     *
     * @return array{remote_settings: bool, sampling: array<string, float>, filtering: array<string, bool>}
     */
    private function appSettings(): array
    {
        $sampling = [];
        foreach (['requests', 'commands', 'exceptions', 'scheduled_tasks'] as $key) {
            $value = config("watchtower.sampling.{$key}");
            if (is_numeric($value)) {
                $sampling[$key] = (float) $value;
            }
        }

        $filtering = [];
        foreach (['ignore_cache_events', 'ignore_mail', 'ignore_notifications', 'ignore_outgoing_requests', 'ignore_queries'] as $key) {
            $filtering[$key] = self::bool(config("watchtower.filtering.{$key}"));
        }

        return [
            'remote_settings' => self::bool(config('watchtower.remote_settings', true)),
            'sampling' => $sampling,
            'filtering' => $filtering,
        ];
    }

    /**
     * A config value as a boolean, read like `.env` values: "true", "1", "on" and "yes" are true.
     */
    private static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) && in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * The agent reads its settings from the process environment. With a cached config
     * (`php artisan optimize` / `config:cache`) Laravel no longer loads `.env`, so the values only
     * exist in the config: copy them over. Variables already set in the environment (shell,
     * Supervisor, Docker) keep priority.
     */
    private function exposeConfigToAgent(): void
    {
        $settings = [
            'WATCHTOWER_BASE_URL' => config('watchtower.base_url'),
            'WATCHTOWER_AGENT_LOG_LEVEL' => config('watchtower.agent.log_level'),
            'WATCHTOWER_SPOOL_PATH' => config('watchtower.agent.spool_path'),
            'WATCHTOWER_SPOOL_MAX_MB' => config('watchtower.agent.spool_max_mb'),
            'WATCHTOWER_SPOOL_MAX_AGE_HOURS' => config('watchtower.agent.spool_max_age_hours'),
        ];

        foreach ($settings as $name => $value) {
            if ($value === null || isset($_SERVER[$name]) || getenv($name) !== false) {
                continue;
            }

            // An empty spool path is meaningful (it turns the spool off), so strings are kept as is.
            $_SERVER[$name] = (string) $value; // @phpstan-ignore cast.string
        }
    }
}
