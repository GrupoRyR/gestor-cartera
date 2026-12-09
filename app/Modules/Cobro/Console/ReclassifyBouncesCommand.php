<?php

namespace App\Modules\Cobro\Console;

use App\Modules\Cobro\Domain\Mail\BounceDetector;
use App\Modules\Cobro\Infrastructure\Mail\BounceLinked;
use App\Modules\Cobro\Infrastructure\Mail\MailboxSync;
use App\Modules\Cobro\Infrastructure\Persistence\InboundMessage;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * cobro:reclasificar-rebotes: turns into bounces the delivery reports that
 * the inbox sync stored as replies while Graph gave it no message class.
 * Graph no longer finds most of those messages, so it decides only with
 * what was stored (BounceDetector::storedReport(), strict). Each new bounce
 * gets its reason and failed address and raises BounceLinked, so its run
 * item becomes rebotado. Only replies linked to a send are read, and a
 * bounce is never read again, so running it twice changes nothing more.
 * One audit entry ("cobro.bounces.reclassified") lists the changed ids;
 * --dry-run only counts.
 */
final class ReclassifyBouncesCommand extends Command
{
    public const string AUDIT_ACTION = 'cobro.bounces.reclassified';

    /**
     * @var string
     */
    protected $signature = 'cobro:reclasificar-rebotes
        {--desde= : Solo los mensajes recibidos desde esta fecha (AAAA-MM-DD)}
        {--dry-run : Solo cuenta; no cambia nada}';

    /**
     * @var string
     */
    protected $description = 'Marca como rebote los informes de entrega que quedaron guardados como respuestas';

    public function handle(BounceDetector $bounces, MailboxSync $sync, AuditLogger $audit): int
    {
        $since = $this->since();

        if ($since === false) {
            $this->error(__('cobro::respuestas.reclasificar.fecha_invalida'));

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $reviewed = 0;
        $changed = [];

        $query = InboundMessage::query()
            ->with('sentMessage')
            ->where('is_bounce', false)
            ->whereNotNull('sent_message_id')
            ->when($since !== null, fn ($query) => $query->where('received_at', '>=', $since))
            ->orderBy('id');

        try {
            foreach ($query->lazyById() as $message) {
                $reviewed++;
                $sent = $message->sentMessage;
                $text = $message->body ?? $message->preview;

                if ($sent === null || ! $bounces->storedReport($sync->envelope((string) $message->from_address, null, null, $message->company), $message->subject, $text, $sent->recipients)) {
                    continue;
                }

                if ($dryRun) {
                    $changed[] = $message->id;

                    continue;
                }

                if ($this->markBounced($message, $bounces, $sent->recipients)) {
                    $changed[] = $message->id;
                    event(new BounceLinked($message->refresh()));
                }
            }
        } finally {
            // Also when a BounceLinked listener fails: the bounces already
            // saved stay audited.
            if (! $dryRun && $changed !== []) {
                $audit->record(self::AUDIT_ACTION, context: ['desde' => $since?->toDateString(), 'ids' => $changed]);
            }
        }

        if ($dryRun) {
            $this->info(__('cobro::respuestas.reclasificar.prueba', ['cambios' => count($changed), 'revisados' => $reviewed]));

            return self::SUCCESS;
        }

        $this->info(__('cobro::respuestas.reclasificar.hecho', ['cambios' => count($changed), 'revisados' => $reviewed]));

        return self::SUCCESS;
    }

    /**
     * The start of --desde in Bogotá; null without it, false when invalid.
     */
    private function since(): CarbonImmutable|false|null
    {
        $value = trim((string) $this->option('desde'));

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, CobroServiceProvider::TIMEZONE);
        } catch (Throwable) {
            return false;
        }

        // createFromFormat() rolls 2026-02-31 over into March.
        return $date !== null && $date->format('Y-m-d') === $value ? $date : false;
    }

    /**
     * Saves $message as a bounce, only while it is still a reply; whether
     * it did.
     *
     * @param  list<string>  $recipients
     */
    private function markBounced(InboundMessage $message, BounceDetector $bounces, array $recipients): bool
    {
        $bounce = $bounces->read((string) $message->body, $message->preview, $recipients, [$message->mailbox]);

        return InboundMessage::query()->whereKey($message->id)->where('is_bounce', false)->update([
            'is_bounce' => true,
            'bounce_reason' => $bounce->reason,
            'bounced_recipient' => $bounce->recipient,
        ]) === 1;
    }
}
