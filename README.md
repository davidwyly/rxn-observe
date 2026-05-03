# rxn-observe

Observability listeners for the [Rxn](https://github.com/davidwyly/rxn)
framework's PSR-14 event surface. Drop in an `OpenTelemetryListener`
and every Rxn request produces an OpenTelemetry span tree — root
request span, per-middleware children, handler span, route metadata,
binder + validation as span events.

> Status: alpha. Tracks Rxn's `Observability\Event\*` shape; bumps
> when those events change.

## Why this is a separate package

Rxn's core ships the substrate — eight first-party events
(`RequestReceived`, `MiddlewareEntered/Exited`, `RouteMatched`,
`BinderInvoked`, `ValidationCompleted`, `HandlerInvoked`,
`ResponseEmitted`) dispatched through PSR-14. Apps that don't
subscribe pay a single bool read per emit point.

Vendor adapters (OpenTelemetry, Prometheus, structured logging
backends) live here so the framework's own composer manifest
doesn't grow a tracing-SDK dependency. The split mirrors how
`davidwyly/rxn-orm` carries the query builder out of the framework
core.

## Install

```bash
composer require davidwyly/rxn-observe open-telemetry/sdk
```

The OpenTelemetry SDK is a `suggest`, not a `require` — apps
pick the version + exporter they want. `open-telemetry/api`
(interfaces only) is the hard requirement.

## Wire it up

```php
use OpenTelemetry\SDK\Trace\TracerProvider;
use Rxn\Framework\Event\EventDispatcher;
use Rxn\Framework\Event\ListenerProvider;
use Rxn\Framework\Observability\Event\FrameworkEvent;
use Rxn\Framework\Observability\Events;
use Rxn\Observe\OpenTelemetryListener;

// Build whatever exporter your collector expects (OTLP, Jaeger, ...).
$tracerProvider = TracerProvider::builder()
    ->addSpanProcessor(/* SimpleSpanProcessor / BatchSpanProcessor */)
    ->build();
$tracer = $tracerProvider->getTracer('your-app');

// One listener subscribes to every framework event.
$listener = new OpenTelemetryListener($tracer);
$provider = new ListenerProvider();
$provider->listen(FrameworkEvent::class, $listener);

Events::useDispatcher(new EventDispatcher($provider));

// From this point, every App::serve() request emits spans.
```

## What you get

Span tree for `GET /users/42`:

```
rxn.request GET /users/42                  http.method=GET, http.route=/users/{id:int}, http.status_code=200
├── rxn.middleware BearerAuth              rxn.middleware.class=Acme\BearerAuth, index=0
├── rxn.middleware Cors                    index=1
└── rxn.handler Acme\UserController::show  rxn.handler=Acme\UserController::show
       ├── event: rxn.binder.invoked       class=Acme\ShowUserRequest, path=compiled
       └── event: rxn.validation.completed failure_count=0
```

- `RouteMatched` tags the root with the **template** (low cardinality),
  not the resolved URL — exactly what dashboards want.
- `BinderInvoked` and `ValidationCompleted` are recorded as **span
  events**, not child spans. They're metadata about the active work,
  not separate work.
- 5xx responses flip the root span to `STATUS_ERROR`. 4xx don't —
  client errors aren't server failures.
- Middleware exceptions are recorded via `recordException()` and
  flip the middleware span to `STATUS_ERROR`.

## What this package is *not*

- It's not an OpenTelemetry SDK. It produces spans against the SDK
  you bring.
- It's not a metrics package. Prometheus / OTel metrics will land
  here as a separate listener (`MetricsListener`) over the same
  event surface.
- It's not a tracing-context propagator. Rxn's core ships
  `Rxn\Framework\Http\Tracing\TraceContext` (W3C-compliant) and
  `Rxn\Framework\Http\Middleware\TraceContext` (PSR-15 ingress +
  outbound propagation). This listener consumes the trace id those
  set up.

## Tests

```bash
composer install
vendor/bin/phpunit
```

The test suite exercises the listener against the OTel SDK's
in-memory exporter — no collector needed.

## License

MIT.
