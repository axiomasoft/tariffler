<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Illuminate\Database\PostgresConnection;
use Tariffler\Quotas\Data\BillableLine;
use UnexpectedValueException;

/** The test receiver lives in the control database and survives both local restores. */
final readonly class E72RemoteReceipts
{
    public function __construct(private PostgresConnection $db, private string $table)
    {
        $table = $db->getQueryGrammar()->wrapTable($table);
        $db->statement(<<<SQL
            CREATE TABLE $table (
                window_id uuid NOT NULL, out_seq numeric(38,0) NOT NULL, line_key text NOT NULL,
                export_revision numeric(38,0) NOT NULL, digest text NOT NULL, payload text NOT NULL,
                amount_minor numeric(38,0) NOT NULL,
                PRIMARY KEY (line_key, export_revision), UNIQUE (window_id, out_seq)
            )
            SQL);
    }

    public function close(): void
    {
        $this->db->getSchemaBuilder()->drop($this->table);
    }

    public function accept(BillableLine $line): bool
    {
        $row = self::receipt($line);
        if (! hash_equals($line->digest, hash('sha256', $line->payload))) {
            throw new UnexpectedValueException('outbox_digest_mismatch');
        }
        $table = $this->db->table($this->table);
        $inserted = $table->insertOrIgnore($row) === 1;
        if (! $inserted && (array) $table->where('line_key', $line->lineKey)->where('export_revision', $line->exportRevision)->first() !== $row) {
            throw new UnexpectedValueException('remote_delivery_conflict');
        }

        return $inserted;
    }

    public function receipts(string $window): array
    {
        return $this->db->table($this->table)->where('window_id', $window)->orderBy('out_seq')
            ->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    /** @param list<BillableLine> $lines */
    public static function reconcile(array $lines, array $receipts, string $localThrough): string
    {
        $through = '0';
        foreach ($receipts as $index => $receipt) {
            $through = bcadd($through, '1', 0);
            if ($through !== $receipt['out_seq']) {
                throw new UnexpectedValueException('remote_position_gap');
            }
            $line = $lines[$index] ?? throw new UnexpectedValueException('remote_ahead');
            if ($line->outSeq !== $through) {
                throw new UnexpectedValueException('local_position_gap');
            }
            if (! hash_equals($line->digest, hash('sha256', $line->payload)) || self::receipt($line) !== $receipt) {
                throw new UnexpectedValueException('remote_receipt_mismatch');
            }
        }
        if ($localThrough !== $through || count($lines) !== count($receipts)) {
            throw new UnexpectedValueException('outbox_frontier_mismatch');
        }

        return $through;
    }

    private static function receipt(BillableLine $line): array
    {
        return [
            'window_id' => $line->windowId, 'out_seq' => $line->outSeq, 'line_key' => $line->lineKey,
            'export_revision' => $line->exportRevision, 'digest' => $line->digest, 'payload' => $line->payload,
            'amount_minor' => bcmul($line->quantity, '7', 0),
        ];
    }
}
