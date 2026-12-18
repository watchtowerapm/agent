<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\WithEnv;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Watchtower\Laravel\Compatibility;

use function array_shift;
use function collect;
use function version_compare;

class TraceHeaderTest extends TestCase
{
    private const HEADER = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01';

    private const TRACE = '0af76519-16cd-43dd-8448-eb211c80319c';

    private const CLOUD_ID = '00000000-0000-0000-0000-000000000099';

    protected function setUp(): void
    {
        $this->forceRequestExecutionState();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Don't leave a forced request behind for other tests.
        Env::getRepository()->clear('WATCHTOWER_FORCE_REQUEST');
    }

    public function test_a_valid_header_becomes_the_trace_but_not_the_id(): void
    {
        $this->prepare(self::HEADER);

        $this->assertSame(self::TRACE, $this->core->executionState->trace);
        $this->assertSame(self::TRACE, Compatibility::getTraceIdFromContext());
        $this->assertNotSame(self::TRACE, $this->core->executionState->id);
    }

    public function test_two_requests_with_the_same_header_have_their_own_ids(): void
    {
        $this->prepare(self::HEADER);
        $first = $this->core->executionState->id;

        $this->prepare(self::HEADER);

        $this->assertSame(self::TRACE, $this->core->executionState->trace);
        $this->assertNotSame($first, $this->core->executionState->id);
    }

    #[DataProvider('ignoredHeaders')]
    public function test_it_ignores_a_header_that_is_not_valid(?string $header): void
    {
        $uuids = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'];
        $this->core->uuid->uuidResolver = function () use (&$uuids) {
            return array_shift($uuids);
        };

        $this->prepare($header);

        $this->assertSame('11111111-1111-4111-8111-111111111111', $this->core->executionState->trace);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $this->core->executionState->id);
    }

    public static function ignoredHeaders(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'not a traceparent' => ['nope'];
        yield 'all-zero trace-id' => ['00-00000000000000000000000000000000-b7ad6b7169203331-01'];
        yield 'all-zero parent-id' => ['00-0af7651916cd43dd8448eb211c80319c-0000000000000000-01'];
        yield 'another version' => ['01-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'];
        yield 'extra fields' => [self::HEADER.'-00'];
        yield 'uppercase' => ['00-0AF7651916CD43DD8448EB211C80319C-b7ad6b7169203331-01'];
        yield 'short trace-id' => ['00-0af7651916cd43dd8448eb211c80319-b7ad6b7169203331-01'];
        yield 'two headers joined' => [self::HEADER.', '.self::HEADER];
        yield 'trailing newline' => [self::HEADER."\n"];
    }

    #[WithEnv('WATCHTOWER_TRACE_HEADER', 'false')]
    public function test_it_can_be_turned_off(): void
    {
        $this->prepare(self::HEADER);

        $this->assertNotSame(self::TRACE, $this->core->executionState->trace);
    }

    #[WithEnv('LARAVEL_CLOUD', '1')]
    public function test_it_wins_over_the_cloud_request_id(): void
    {
        $this->prepare(self::HEADER, ['HTTP_CLOUD_REQUEST_ID' => self::CLOUD_ID]);

        $this->assertSame(self::TRACE, $this->core->executionState->trace);
    }

    #[WithEnv('LARAVEL_CLOUD', '1')]
    public function test_the_cloud_request_id_is_used_when_the_header_is_not_valid(): void
    {
        $this->prepare('nope', ['HTTP_CLOUD_REQUEST_ID' => self::CLOUD_ID]);

        $this->assertSame(self::CLOUD_ID, $this->core->executionState->trace);
        $this->assertNotSame(self::CLOUD_ID, $this->core->executionState->id);
    }

    // Outside Octane the trace is set while the app boots, from the server variables.

    #[WithEnv('HTTP_TRACEPARENT', self::HEADER)]
    public function test_the_header_is_adopted_when_the_app_boots_for_the_request(): void
    {
        $this->assertSame(self::TRACE, $this->core->executionState->trace);
        if (version_compare(Application::VERSION, '11.0.0', '>=')) {
            // Laravel 10 has no Context, and the fallback store is reset while the test app boots.
            $this->assertSame(self::TRACE, Compatibility::getTraceIdFromContext());
        }
        $this->assertNotSame(self::TRACE, $this->core->executionState->id);
    }

    #[WithEnv('HTTP_TRACEPARENT', '01-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01')]
    public function test_a_header_that_is_not_valid_is_ignored_on_boot(): void
    {
        $this->assertNotSame(self::TRACE, $this->core->executionState->trace);
        $this->assertNotSame($this->core->executionState->trace, $this->core->executionState->id);
    }

    #[WithEnv('HTTP_TRACEPARENT', self::HEADER)]
    #[WithEnv('WATCHTOWER_TRACE_HEADER', 'false')]
    public function test_it_can_be_turned_off_on_boot(): void
    {
        $this->assertNotSame(self::TRACE, $this->core->executionState->trace);
    }

    #[WithEnv('HTTP_TRACEPARENT', self::HEADER)]
    #[WithEnv('HTTP_CLOUD_REQUEST_ID', self::CLOUD_ID)]
    #[WithEnv('LARAVEL_CLOUD', '1')]
    public function test_it_wins_over_the_cloud_request_id_on_boot(): void
    {
        $this->assertSame(self::TRACE, $this->core->executionState->trace);
    }

    #[WithEnv('WATCHTOWER_REQUEST_SAMPLE_RATE', '0')]
    public function test_the_header_does_not_record_a_request_left_out_by_sampling(): void
    {
        $ingest = $this->fakeIngest();
        Route::get('/users', fn () => User::count());

        $this->prepare(self::HEADER);
        $this->get('/users', ['traceparent' => self::HEADER])->assertOk();

        $this->assertSame(self::TRACE, $this->core->executionState->trace);
        $this->assertFalse($this->core->sampling());
        $ingest->assertWrittenTimes(0);
    }

    public function test_the_sampled_flag_does_not_leave_a_request_out(): void
    {
        $ingest = $this->fakeIngest();
        Route::get('/users', fn () => User::count());
        $header = '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-00';

        $this->prepare($header);
        $id = $this->core->executionState->id;
        $this->get('/users', ['traceparent' => $header])->assertOk();

        $ingest->assertWrittenTimes(1);
        $ingest->assertLatestWrite('request:0.trace_id', self::TRACE);
        $ingest->assertLatestWrite('query:0.trace_id', self::TRACE);
        $ingest->assertLatestWrite('query:0.execution_id', $id);
    }

    public function test_requests_in_one_trace_are_told_apart_by_the_id_they_share_with_their_events(): void
    {
        $ingest = $this->fakeIngest();
        Route::get('/users', fn () => User::count());
        $ids = [];

        foreach ([1, 2] as $written) {
            $this->prepare(self::HEADER);
            $this->get('/users', ['traceparent' => self::HEADER])->assertOk();

            $ingest->assertWrittenTimes($written);
            $records = collect($ingest->decodedWrites()->last());
            $request = $records->firstWhere('t', 'request');
            $query = $records->firstWhere('t', 'query');

            $this->assertSame(self::TRACE, $request['trace_id']);
            $this->assertSame('request', $request['execution_source']);
            $this->assertSame($request['execution_id'], $query['execution_id']);
            $ids[] = $request['execution_id'];
        }

        $this->assertNotSame(self::TRACE, $ids[0]);
        $this->assertNotSame($ids[0], $ids[1]);
    }

    /**
     * @param  array<string, string>  $server
     */
    private function prepare(?string $header, array $server = []): void
    {
        if ($header !== null) {
            $server['HTTP_TRACEPARENT'] = $header;
        }

        $this->core->prepareForRequest(Request::create('/', 'GET', server: $server));
    }
}
