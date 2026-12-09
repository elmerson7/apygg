<?php

namespace App\Jobs;

use App\Contracts\InboundWebhookHandlerInterface;
use App\Helpers\Cfg;
use App\Integrations\Exceptions\PermanentIntegrationError;
use App\Models\InboundWebhookReceipt;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Procesa un recibo de webhook entrante con el handler registrado para su proveedor.
 *
 * - Reclamo exclusivo con un UPDATE condicional (`processing` + token + arrendamiento): solo un worker ejecuta el handler;
 *   quien ve un reclamo vigente o un recibo procesado sale sin ejecutarlo. Los cierres solo valen para el reclamo propio.
 * - Corre en el tenant del recibo (si lo tiene y la multiempresa está activa).
 * - Si los `release()` por esperar un reclamo ajeno agotan los intentos, Laravel lo marca `failed` con
 *   `MaxAttemptsExceededException`: eso NO es un fallo del webhook (el otro worker lo procesa o ya lo hizo), así que `failed()`
 *   no lo reporta a Sentry ni toca el recibo; el barrido retoma un `processing` caducado.
 * - Fallo del handler: recibo `failed` + excepción relanzada, la cola reintenta con backoff
 *   (`integrations.inbound_webhooks.tries/backoff`). `PermanentIntegrationError`: `failed` sin reintento.
 */
class ProcessInboundWebhookJob extends Job
{
    public function __construct(protected int $receiptId)
    {
        parent::__construct();

        $this->tries = max(1, Cfg::int('integrations.inbound_webhooks.tries', 5));
        /** @var array<int, int|string> $backoff */
        $backoff = (array) config('integrations.inbound_webhooks.backoff', [30, 120, 600, 1800]);
        $this->backoff = array_map(intval(...), $backoff);
    }

    public function process(TenantContext $context): void
    {
        $receipt = InboundWebhookReceipt::query()->find($this->receiptId);

        if (! $receipt instanceof InboundWebhookReceipt) {
            return;
        }

        if ($receipt->tenant_id !== null && $context->enabled()) {
            $context->run(Tenant::query()->findOrFail($receipt->tenant_id), fn () => $this->handleReceipt($receipt));

            return;
        }

        $this->handleReceipt($receipt);
    }

    private function handleReceipt(InboundWebhookReceipt $receipt): void
    {
        if (! $receipt->claimAttempt()) {
            // Reclamo ajeno vigente: si el otro worker murió (timeout), su arrendamiento caduca y alguien debe retomarlo.
            // Salir con `return` daría el job por terminado y dejaría la recuperación solo al barrido; se libera la
            // tarea hasta que caduque (el reintento lo reclama entonces). Si el otro worker acaba bien, el recibo queda
            // `processed` y el reintento sale sin hacer nada. Consume un intento de cola (tries 5), pero el recibo
            // nunca queda abandonado: si se agotan, el barrido retoma el `processing` caducado.
            $remaining = $receipt->fresh()?->leaseRemaining() ?? 0;

            if ($remaining > 0) {
                $this->release($remaining + 1);
            }

            return;
        }

        $handlerClass = config("integrations.inbound_webhooks.providers.{$receipt->provider}.handler");

        try {
            $handler = is_string($handlerClass) ? app($handlerClass) : null;

            if (! $handler instanceof InboundWebhookHandlerInterface) {
                throw new PermanentIntegrationError("Sin handler válido para el proveedor {$receipt->provider}", $receipt->provider);
            }

            $handler->handle($receipt);
            $receipt->markProcessed();
        } catch (PermanentIntegrationError $e) {
            $receipt->markFailed(class_basename($e).': '.$e->getMessage());
        } catch (Throwable $e) {
            $receipt->markFailed(class_basename($e).': '.$e->getMessage());

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        // `TimeoutExceededException` hereda de `MaxAttemptsExceededException`, pero es el handler PROPIO el que superó el
        // tiempo: el recibo sigue `processing` con el arrendamiento de este mismo job (failed() corre en una instancia
        // deserializada y no puede saber qué token reclamó el `process()` original), así que no se puede distinguir de un
        // reclamo ajeno; se reporta siempre.
        if (! $exception instanceof TimeoutExceededException
            && $exception instanceof MaxAttemptsExceededException
            && $this->receiptHandledByAnotherWorker()) {
            $this->log('warning', 'ProcessInboundWebhookJob sin intentos mientras otro worker procesaba el recibo; no es un fallo.', ['receipt_id' => $this->receiptId]);

            return;
        }

        parent::failed($exception);
    }

    /** El recibo ya está `processed` o con un reclamo vigente de otro worker: esperar no es un fallo del webhook. */
    private function receiptHandledByAnotherWorker(): bool
    {
        $receipt = InboundWebhookReceipt::query()->find($this->receiptId);

        return $receipt instanceof InboundWebhookReceipt
            && ($receipt->status === InboundWebhookReceipt::STATUS_PROCESSED || $receipt->leaseRemaining() > 0);
    }
}
