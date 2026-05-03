<?php declare(strict_types=1);

namespace Rxn\Observe\Tests;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Rxn\Framework\Observability\Event\BinderInvoked;
use Rxn\Framework\Observability\Event\HandlerInvoked;
use Rxn\Framework\Observability\Event\MiddlewareEntered;
use Rxn\Framework\Observability\Event\MiddlewareExited;
use Rxn\Framework\Observability\Event\RequestReceived;
use Rxn\Framework\Observability\Event\ResponseEmitted;
use Rxn\Framework\Observability\Event\RouteMatched;
use Rxn\Framework\Observability\Event\ValidationCompleted;
use Rxn\Observe\OpenTelemetryListener;

/**
 * End-to-end-ish integration test for the OTel listener.
 *
 * The events fired below are the same shape `App::serve()` would
 * fire in a real request — we drive them by hand so the test
 * doesn't need a full HTTP stack. Each test exercises one
 * lifecycle property:
 *
 *   1. Span tree forms correctly: root request, middleware
 *      children, handler child, middlewares parented to root,
 *      handler parented to root (NOT to a middleware), middlewares
 *      LIFO-nested.
 *   2. RouteMatched tags the root span with `http.route`.
 *   3. ResponseEmitted tags status code; 5xx flips status.
 *   4. Middleware throws → span has an exception event + ERROR
 *      status.
 *   5. BinderInvoked / ValidationCompleted appear as span events
 *      on the active span, not as their own children.
 *   6. Mismatched pair-ids on exit events fail silently — the
 *      listener doesn't crash the request when it gets a bogus
 *      payload.
 */
final class OpenTelemetryListenerTest extends TestCase
{
    private InMemoryExporter $exporter;
    private TracerProvider $tracerProvider;
    private OpenTelemetryListener $listener;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        // SimpleSpanProcessor flushes synchronously on
        // `Span::end()` — the in-memory list is populated before
        // the test reads it, no shutdown / flush plumbing.
        $this->tracerProvider = new TracerProvider(
            new SimpleSpanProcessor($this->exporter),
        );
        $tracer = $this->tracerProvider->getTracer('rxn-observe-test');
        $this->listener = new OpenTelemetryListener($tracer);
    }

    protected function tearDown(): void
    {
        $this->tracerProvider->shutdown();
    }

    public function testHappyPathProducesRequestRootWithMiddlewareAndHandlerChildren(): void
    {
        $reqPair = 'req-1';
        $mwPair  = 'mw-1';
        $hPair   = 'h-1';

        ($this->listener)(new RequestReceived(
            $reqPair,
            new ServerRequest('GET', '/users/42'),
        ));
        ($this->listener)(new RouteMatched('GET', '/users/{id:int}', ['id' => '42'], $reqPair));
        ($this->listener)(new MiddlewareEntered($mwPair, 'Acme\\BearerAuth', 0, new ServerRequest('GET', '/users/42')));
        ($this->listener)(new HandlerInvoked($hPair, HandlerInvoked::STATE_ENTERED, 'Acme\\UserController::show'));
        ($this->listener)(new HandlerInvoked($hPair, HandlerInvoked::STATE_EXITED, 'Acme\\UserController::show'));
        ($this->listener)(new MiddlewareExited($mwPair, 'Acme\\BearerAuth', 0, new Response(200), null));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(200)));

        $spans = $this->exporter->getSpans();
        $this->assertCount(3, $spans, 'one root + middleware + handler');

        // Spans are exported in END order, so deepest-first:
        // handler (ends first), then middleware, then root.
        $handlerSpan = $spans[0];
        $mwSpan      = $spans[1];
        $rootSpan    = $spans[2];

        $this->assertSame('rxn.handler Acme\\UserController::show', $handlerSpan->getName());
        $this->assertSame('rxn.middleware BearerAuth', $mwSpan->getName());
        $this->assertSame('rxn.request GET /users/42', $rootSpan->getName());

        // Tree shape: handler parents to middleware (handler ran
        // INSIDE the middleware in our event sequence), middleware
        // parents to root, root has no parent.
        $this->assertSame($mwSpan->getSpanId(), $handlerSpan->getParentSpanId());
        $this->assertSame($rootSpan->getSpanId(), $mwSpan->getParentSpanId());
        $this->assertFalse($rootSpan->getParentContext()->isValid(), 'root span has no parent');

        // RouteMatched populated the http.route attribute on root.
        $this->assertSame('/users/{id:int}', $rootSpan->getAttributes()->get('http.route'));
        $this->assertSame('GET', $rootSpan->getAttributes()->get('http.method'));
        $this->assertSame(200, $rootSpan->getAttributes()->get('http.status_code'));
    }

    public function testMiddlewareThrowsRecordsExceptionAndSetsErrorStatus(): void
    {
        $reqPair = 'req-2';
        $mwPair  = 'mw-2';

        ($this->listener)(new RequestReceived($reqPair, new ServerRequest('POST', '/x')));
        ($this->listener)(new MiddlewareEntered($mwPair, 'Acme\\Boom', 0, new ServerRequest('POST', '/x')));
        ($this->listener)(new MiddlewareExited(
            $mwPair,
            'Acme\\Boom',
            0,
            null,
            new \RuntimeException('kaboom'),
        ));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(500)));

        $spans = $this->exporter->getSpans();
        $mwSpan = $spans[0];

        $events = $mwSpan->getEvents();
        $this->assertNotEmpty($events, 'recordException must add a span event');
        $this->assertSame(StatusCode::STATUS_ERROR, $mwSpan->getStatus()->getCode());
    }

    public function testFiveHundredResponseFlipsRootSpanStatusToError(): void
    {
        $reqPair = 'req-3';
        ($this->listener)(new RequestReceived($reqPair, new ServerRequest('GET', '/oops')));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(503)));

        $rootSpan = $this->exporter->getSpans()[0];
        $this->assertSame(503, $rootSpan->getAttributes()->get('http.status_code'));
        $this->assertSame(StatusCode::STATUS_ERROR, $rootSpan->getStatus()->getCode());
    }

    public function testFourHundredResponseDoesNotFlipStatusToError(): void
    {
        // 4xx is a client error from the framework's perspective —
        // a bad request, not a server failure. The root span stays
        // UNSET status so dashboards don't conflate "user typed
        // wrong path" with "server crashed".
        $reqPair = 'req-4';
        ($this->listener)(new RequestReceived($reqPair, new ServerRequest('GET', '/missing')));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(404)));

        $rootSpan = $this->exporter->getSpans()[0];
        $this->assertSame(404, $rootSpan->getAttributes()->get('http.status_code'));
        $this->assertNotSame(StatusCode::STATUS_ERROR, $rootSpan->getStatus()->getCode());
    }

    public function testBinderEventsAreSpanEventsOnTheActiveSpan(): void
    {
        // BinderInvoked + ValidationCompleted attach to whatever
        // span is currently active. Cheaper + cleaner in trace
        // viewers than a separate child span — bind/validate is
        // metadata about the active work, not separate work.
        $reqPair = 'req-5';
        $hPair   = 'h-5';

        ($this->listener)(new RequestReceived($reqPair, new ServerRequest('POST', '/products')));
        ($this->listener)(new HandlerInvoked($hPair, HandlerInvoked::STATE_ENTERED, 'Acme\\ProductController::create'));
        ($this->listener)(new BinderInvoked('Acme\\CreateProduct', BinderInvoked::PATH_COMPILED, $reqPair));
        ($this->listener)(new ValidationCompleted('Acme\\CreateProduct', [], $reqPair));
        ($this->listener)(new HandlerInvoked($hPair, HandlerInvoked::STATE_EXITED, 'Acme\\ProductController::create'));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(201)));

        $spans = $this->exporter->getSpans();
        $this->assertCount(2, $spans, 'binder/validation must NOT spawn child spans');

        $handlerSpan = $spans[0];
        $events      = $handlerSpan->getEvents();
        $names       = array_map(static fn ($e) => $e->getName(), $events);
        $this->assertContains('rxn.binder.invoked', $names);
        $this->assertContains('rxn.validation.completed', $names);
    }

    public function testValidationFailuresSurfaceAsFailureFieldsAttribute(): void
    {
        $reqPair = 'req-6';
        ($this->listener)(new RequestReceived($reqPair, new ServerRequest('POST', '/x')));
        ($this->listener)(new ValidationCompleted(
            'Acme\\CreateProduct',
            ['name' => ['is required'], 'price' => ['type mismatch']],
            $reqPair,
        ));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(422)));

        $rootSpan = $this->exporter->getSpans()[0];
        $valEvent = null;
        foreach ($rootSpan->getEvents() as $e) {
            if ($e->getName() === 'rxn.validation.completed') {
                $valEvent = $e;
                break;
            }
        }
        $this->assertNotNull($valEvent);
        $this->assertSame(2, $valEvent->getAttributes()->get('rxn.validation.failure_count'));
        $this->assertSame('name,price', $valEvent->getAttributes()->get('rxn.validation.failure_fields'));
    }

    public function testUnknownPairIdOnExitFailsSilentlyInsteadOfCrashing(): void
    {
        // Defensive shape: if a producer fires an `Exited` event
        // for a `pairId` we never saw an `Entered` for, the
        // listener must not throw. Otherwise a producer bug would
        // cascade through every listener, breaking observability
        // entirely instead of just dropping the orphan event.
        ($this->listener)(new MiddlewareExited('never-saw-this', 'Acme\\X', 0, new Response(200), null));
        ($this->listener)(new ResponseEmitted('also-never-saw', new Response(200)));
        ($this->listener)(new HandlerInvoked('orphan', HandlerInvoked::STATE_EXITED, 'Acme\\Y::z'));

        $this->assertCount(0, $this->exporter->getSpans());
    }

    public function testRouteMatchedWithoutPairIdIsIgnored(): void
    {
        // RouteMatched can be fired by callers driving the
        // Router directly (no App::serve scope), in which case
        // its pairId is null. The listener must skip silently —
        // no root span open to tag.
        ($this->listener)(new RouteMatched('GET', '/x', [], null));
        $this->assertCount(0, $this->exporter->getSpans());
    }

    public function testMiddlewareSpanShortNameStripsNamespace(): void
    {
        $reqPair = 'req-7';
        $mwPair  = 'mw-7';
        ($this->listener)(new RequestReceived($reqPair, new ServerRequest('GET', '/x')));
        ($this->listener)(new MiddlewareEntered(
            $mwPair,
            'Long\\Vendor\\Path\\To\\AuthMiddleware',
            0,
            new ServerRequest('GET', '/x'),
        ));
        ($this->listener)(new MiddlewareExited($mwPair, 'Long\\Vendor\\Path\\To\\AuthMiddleware', 0, new Response(200), null));
        ($this->listener)(new ResponseEmitted($reqPair, new Response(200)));

        $mwSpan = $this->exporter->getSpans()[0];
        $this->assertSame('rxn.middleware AuthMiddleware', $mwSpan->getName());
        // FQCN preserved on the attribute for users who want it.
        $this->assertSame(
            'Long\\Vendor\\Path\\To\\AuthMiddleware',
            $mwSpan->getAttributes()->get('rxn.middleware.class'),
        );
    }
}
