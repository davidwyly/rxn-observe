<?php declare(strict_types=1);

namespace Rxn\Observe;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\ScopeInterface;
use Rxn\Framework\Observability\Event\BinderInvoked;
use Rxn\Framework\Observability\Event\FrameworkEvent;
use Rxn\Framework\Observability\Event\HandlerInvoked;
use Rxn\Framework\Observability\Event\MiddlewareEntered;
use Rxn\Framework\Observability\Event\MiddlewareExited;
use Rxn\Framework\Observability\Event\RequestReceived;
use Rxn\Framework\Observability\Event\ResponseEmitted;
use Rxn\Framework\Observability\Event\RouteMatched;
use Rxn\Framework\Observability\Event\ValidationCompleted;

/**
 * PSR-14 listener that turns Rxn's framework events into an
 * OpenTelemetry span tree. Subscribe once on the framework's
 * `FrameworkEvent` marker interface; every concrete event flows
 * through `__invoke()` and gets translated into the matching
 * OTel call.
 *
 *   $tracer   = $tracerProvider->getTracer('rxn-observe');
 *   $listener = new OpenTelemetryListener($tracer);
 *
 *   $provider = new ListenerProvider();
 *   $provider->listen(FrameworkEvent::class, $listener);
 *   Events::useDispatcher(new EventDispatcher($provider));
 *
 * Span shape:
 *
 *   rxn.request GET /users/{id:int}        ← root, opened on RequestReceived
 *     rxn.middleware BearerAuth            ← from MiddlewareEntered/Exited
 *     rxn.middleware Cors
 *     rxn.handler Acme\UserController::show  ← from HandlerInvoked
 *
 * `RouteMatched` tags the root span with `http.route` (the
 * template); `BinderInvoked` and `ValidationCompleted` are
 * recorded as span events on whatever span is currently active.
 *
 * Sync-only — same posture as the framework's `Events`
 * dispatcher slot. Standard PHP SAPIs serialise requests so the
 * per-pairId tracking is safe; coroutine runtimes (Swoole /
 * fibers) need a request-scoped variant that doesn't share
 * state across in-flight requests.
 */
final class OpenTelemetryListener
{
    /**
     * Open span + scope keyed by the event's `pairId`. On the
     * matching exit event, we look the entry up, detach the
     * scope (popping the OTel Context stack), and end the span.
     *
     * @var array<string, array{span: SpanInterface, scope: ScopeInterface}>
     */
    private array $byPairId = [];

    public function __construct(
        private readonly TracerInterface $tracer,
    ) {}

    /**
     * PSR-14 callable shape. Single entry point; dispatches by
     * concrete type. Unknown / future framework events fall
     * through to the default arm and are silently ignored —
     * older versions of `rxn-observe` don't crash on a newer
     * `Rxn` that adds events.
     */
    public function __invoke(FrameworkEvent $event): void
    {
        match (true) {
            $event instanceof RequestReceived     => $this->onRequestReceived($event),
            $event instanceof RouteMatched        => $this->onRouteMatched($event),
            $event instanceof MiddlewareEntered   => $this->onMiddlewareEntered($event),
            $event instanceof MiddlewareExited    => $this->onMiddlewareExited($event),
            $event instanceof BinderInvoked       => $this->onBinderInvoked($event),
            $event instanceof ValidationCompleted => $this->onValidationCompleted($event),
            $event instanceof HandlerInvoked      => $this->onHandlerInvoked($event),
            $event instanceof ResponseEmitted     => $this->onResponseEmitted($event),
            default                               => null,
        };
    }

    private function onRequestReceived(RequestReceived $event): void
    {
        $request = $event->request;
        $name    = sprintf('rxn.request %s %s', $request->getMethod(), $request->getUri()->getPath());

        $span = $this->tracer
            ->spanBuilder($name)
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute('http.method', $request->getMethod())
            ->setAttribute('http.target', $request->getUri()->getPath())
            ->startSpan();

        $scope = $span->activate();
        $this->byPairId[$event->pairId] = ['span' => $span, 'scope' => $scope];
    }

    private function onRouteMatched(RouteMatched $event): void
    {
        // RouteMatched isn't a paired event; it tags the request
        // root span (the only span guaranteed open at this point
        // in the lifecycle). The event's `pairId` points at that
        // root.
        if ($event->pairId === null) {
            return;
        }
        $entry = $this->byPairId[$event->pairId] ?? null;
        if ($entry === null) {
            return;
        }
        $entry['span']->setAttribute('http.route', $event->template);
        if ($event->params !== []) {
            // Param values are user-controllable; route them
            // through `rxn.route.params` (a single attribute,
            // joined) rather than letting them inflate cardinality
            // by becoming individual attributes.
            $entry['span']->setAttribute(
                'rxn.route.params',
                implode(',', array_keys($event->params)),
            );
        }
    }

    private function onMiddlewareEntered(MiddlewareEntered $event): void
    {
        $span = $this->tracer
            ->spanBuilder('rxn.middleware ' . self::shortName($event->middlewareClass))
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('rxn.middleware.class', $event->middlewareClass)
            ->setAttribute('rxn.middleware.index', $event->index)
            ->startSpan();
        $scope = $span->activate();
        $this->byPairId[$event->pairId] = ['span' => $span, 'scope' => $scope];
    }

    private function onMiddlewareExited(MiddlewareExited $event): void
    {
        $entry = $this->byPairId[$event->pairId] ?? null;
        if ($entry === null) {
            return;
        }
        if ($event->throwable !== null) {
            $entry['span']->recordException($event->throwable);
            $entry['span']->setStatus(StatusCode::STATUS_ERROR, $event->throwable->getMessage());
        }
        $entry['scope']->detach();
        $entry['span']->end();
        unset($this->byPairId[$event->pairId]);
    }

    private function onBinderInvoked(BinderInvoked $event): void
    {
        // Span event on whatever span is currently active —
        // typically a middleware or the handler. Cheaper than
        // a child span (no clock samples) and captures the
        // compile-cache hit ratio without bloating the tree.
        $current = \OpenTelemetry\API\Trace\Span::getCurrent();
        $current->addEvent('rxn.binder.invoked', [
            'rxn.binder.class' => $event->class,
            'rxn.binder.path'  => $event->path,
        ]);
    }

    private function onValidationCompleted(ValidationCompleted $event): void
    {
        $current = \OpenTelemetry\API\Trace\Span::getCurrent();
        $current->addEvent('rxn.validation.completed', [
            'rxn.validation.class'         => $event->class,
            'rxn.validation.failure_count' => count($event->failures),
            'rxn.validation.failure_fields' => $event->failures === []
                ? ''
                : implode(',', array_keys($event->failures)),
        ]);
    }

    private function onHandlerInvoked(HandlerInvoked $event): void
    {
        if ($event->state === HandlerInvoked::STATE_ENTERED) {
            $span = $this->tracer
                ->spanBuilder('rxn.handler ' . $event->handler)
                ->setSpanKind(SpanKind::KIND_INTERNAL)
                ->setAttribute('rxn.handler', $event->handler)
                ->startSpan();
            $scope = $span->activate();
            $this->byPairId[$event->pairId] = ['span' => $span, 'scope' => $scope];
            return;
        }
        // STATE_EXITED
        $entry = $this->byPairId[$event->pairId] ?? null;
        if ($entry === null) {
            return;
        }
        if ($event->throwable !== null) {
            $entry['span']->recordException($event->throwable);
            $entry['span']->setStatus(StatusCode::STATUS_ERROR, $event->throwable->getMessage());
        }
        $entry['scope']->detach();
        $entry['span']->end();
        unset($this->byPairId[$event->pairId]);
    }

    private function onResponseEmitted(ResponseEmitted $event): void
    {
        $entry = $this->byPairId[$event->pairId] ?? null;
        if ($entry === null) {
            return;
        }
        $status = $event->response->getStatusCode();
        $entry['span']->setAttribute('http.status_code', $status);
        if ($status >= 500) {
            $entry['span']->setStatus(StatusCode::STATUS_ERROR);
        }
        $entry['scope']->detach();
        $entry['span']->end();
        unset($this->byPairId[$event->pairId]);
    }

    /**
     * Unqualified class name for span readability — the FQCN
     * stays on the `rxn.middleware.class` attribute when the
     * full identity is needed.
     */
    private static function shortName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');
        return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
    }
}
