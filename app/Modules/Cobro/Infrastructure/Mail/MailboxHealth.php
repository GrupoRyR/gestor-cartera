<?php

namespace App\Modules\Cobro\Infrastructure\Mail;

use App\Modules\Cobro\Infrastructure\Graph\GraphRequestFailed;
use App\Modules\Cobro\Infrastructure\Persistence\MailboxCursor;
use App\Modules\Core\Contracts\Data\Company;
use Carbon\CarbonImmutable;

/**
 * How the inbox sync of each company stands, for «Informes de envío»: when
 * its inbox was last read and why the last read failed
 * (cobro_mailbox_cursors). The sync runs every five minutes, so an inbox
 * not read for STALE_AFTER_MINUTES means it stopped.
 */
final readonly class MailboxHealth
{
    public const int STALE_AFTER_MINUTES = 60;

    public function __construct(
        public Company $company,
        public string $mailbox,
        public ?CarbonImmutable $syncedAt,
        public ?string $error,
    ) {}

    /**
     * One entry per company of $companies with a configured inbox, in the
     * same order, read with a single query.
     *
     * @param  list<Company>  $companies
     * @return list<self>
     */
    public static function of(array $companies, CompanyMailboxes $mailboxes): array
    {
        $configured = $mailboxes->all();
        $wanted = array_filter($companies, fn (Company $company): bool => isset($configured[$company->code->value]));

        if ($wanted === []) {
            return [];
        }

        $cursors = MailboxCursor::query()
            ->whereIn('mailbox', array_map(fn (Company $company): string => $configured[$company->code->value], $wanted))
            ->get()
            ->keyBy('mailbox');

        return array_values(array_map(function (Company $company) use ($configured, $cursors): self {
            $mailbox = $configured[$company->code->value];
            $cursor = $cursors->get($mailbox);

            return new self(
                $company,
                $mailbox,
                $cursor?->last_synced_at,
                filled($cursor?->last_error) ? $cursor->last_error : null,
            );
        }, $wanted));
    }

    /**
     * Whether the inbox was read, but not for STALE_AFTER_MINUTES.
     */
    public function stale(): bool
    {
        return $this->syncedAt !== null
            && $this->syncedAt->lessThan(CarbonImmutable::now()->subMinutes(self::STALE_AFTER_MINUTES));
    }

    /**
     * Whether the last read failed because Graph has no credential for
     * the company; its message names server variables, so the page says it
     * in plain words instead.
     */
    public function notConfigured(): bool
    {
        return $this->error !== null && str_starts_with($this->error, GraphRequestFailed::NOT_CONFIGURED_MESSAGE);
    }

    public function healthy(): bool
    {
        return $this->error === null && $this->syncedAt !== null && ! $this->stale();
    }
}
