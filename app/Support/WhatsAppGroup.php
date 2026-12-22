<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * مجموعات واتساب — جدول ACCOUNTS.W_MSG_GROUP
 * WhatsApp groups — the ACCOUNTS.W_MSG_GROUP table.
 *
 * G_NUMBER stores the group id only (without @g.us). Reads repair Arabic for display;
 * writes encode Arabic once through `toOracleSearchChars()`. A raw row is exposed for
 * copying `G_NAME` into the queue without re-encoding (see AGENTS.md §6).
 */
final class WhatsAppGroup
{
    public const TABLE = 'ACCOUNTS.W_MSG_GROUP';

    private const SORT_COLUMNS = [
        'seq' => 'SEQ',
        'g_name' => 'G_NAME',
        'g_number' => 'G_NUMBER',
        'is_active' => 'IS_ACTIVE',
    ];

    /**
     * Remove a trailing @g.us and trim — G_NUMBER stores the id only.
     */
    public static function normalizeNumber(string $number): string
    {
        $value = trim($number);

        if (str_ends_with(strtolower($value), '@g.us')) {
            $value = trim(substr($value, 0, -5));
        }

        return $value;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, limit: int}
     */
    public function paginate(string $search, ?bool $active, string $sort, string $dir, int $page, int $limit): array
    {
        $offset = ($page - 1) * $limit;
        $where = '';
        $bindings = [];

        $parts = [];
        if ($search !== '') {
            $parts[] = '(G_NAME LIKE :search_enc OR G_NAME LIKE :search_raw
                          OR G_NUMBER LIKE :search_raw OR CODE LIKE :search_raw
                          OR NOTE LIKE :search_enc OR NOTE LIKE :search_raw)';
            $bindings['search_raw'] = '%'.$search.'%';
            $bindings['search_enc'] = '%'.(ArabicEncoding::toOracleSearchChars($search) ?? $search).'%';
        }
        if ($active !== null) {
            $parts[] = 'NVL(IS_ACTIVE, 0) = :active';
            $bindings['active'] = $active ? 1 : 0;
        }
        if ($parts !== []) {
            $where = 'WHERE '.implode(' AND ', $parts);
        }

        $column = self::SORT_COLUMNS[$sort] ?? 'SEQ';
        $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';

        $rows = DB::connection('oracle')->select(
            'SELECT * FROM (
                SELECT X.*, ROWNUM AS RN FROM (
                    SELECT SEQ, CODE, G_NAME, G_NUMBER, NOTE, IS_ACTIVE, ACC_NO
                      FROM '.self::TABLE." {$where}
                     ORDER BY {$column} {$direction}, SEQ DESC
                ) X WHERE ROWNUM <= :max_row
            ) WHERE RN > :min_row",
            $bindings + ['max_row' => $offset + $limit, 'min_row' => $offset]
        );

        $countRow = (array) DB::connection('oracle')->selectOne(
            'SELECT COUNT(*) AS CNT FROM '.self::TABLE." {$where}",
            $bindings
        );
        $total = (int) ($countRow['CNT'] ?? $countRow['cnt'] ?? 0);

        return [
            'rows' => array_map(fn ($r): array => $this->present((array) $r), $rows),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * Raw row (no Arabic repair) — used to copy G_NAME byte-faithfully into the queue.
     *
     * @return array<string, mixed>|null
     */
    public function findRaw(int $seq): ?array
    {
        $row = DB::connection('oracle')->table(self::TABLE)->where('SEQ', $seq)->first();

        return $row ? array_change_key_case((array) $row, CASE_UPPER) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $seq): ?array
    {
        $row = $this->findRaw($seq);

        return $row ? $this->present($row) : null;
    }

    /**
     * @param  array{g_name: string, g_number: string, code: ?string, note: ?string, is_active: int}  $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $row = (array) DB::connection('oracle')->selectOne('SELECT W_MSG_GROUP_SEQ.NEXTVAL AS NEXT_SEQ FROM DUAL');
        $seq = (int) ($row['NEXT_SEQ'] ?? $row['next_seq'] ?? 0);

        DB::connection('oracle')->table(self::TABLE)->insert([
            'SEQ' => $seq,
            'CODE' => $data['code'],
            'G_NAME' => ArabicEncoding::toOracleSearchChars($data['g_name']),
            'G_NUMBER' => $data['g_number'],
            'NOTE' => $data['note'] !== null ? ArabicEncoding::toOracleSearchChars($data['note']) : null,
            'IS_ACTIVE' => $data['is_active'],
        ]);

        return $this->find($seq) ?? [];
    }

    /**
     * @param  array{g_name: string, g_number: string, code: ?string, note: ?string, is_active: int}  $data
     * @return array<string, mixed>|null
     */
    public function update(int $seq, array $data): ?array
    {
        $exists = DB::connection('oracle')->table(self::TABLE)->where('SEQ', $seq)->exists();
        if (! $exists) {
            return null;
        }

        DB::connection('oracle')->table(self::TABLE)->where('SEQ', $seq)->update([
            'CODE' => $data['code'],
            'G_NAME' => ArabicEncoding::toOracleSearchChars($data['g_name']),
            'G_NUMBER' => $data['g_number'],
            'NOTE' => $data['note'] !== null ? ArabicEncoding::toOracleSearchChars($data['note']) : null,
            'IS_ACTIVE' => $data['is_active'],
        ]);

        return $this->find($seq);
    }

    public function delete(int $seq): bool
    {
        return DB::connection('oracle')->table(self::TABLE)->where('SEQ', $seq)->delete() === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function toggle(int $seq): ?array
    {
        $row = $this->findRaw($seq);
        if ($row === null) {
            return null;
        }

        $next = ((int) ($row['IS_ACTIVE'] ?? 0)) === 1 ? 0 : 1;

        DB::connection('oracle')->table(self::TABLE)->where('SEQ', $seq)->update(['IS_ACTIVE' => $next]);

        return $this->find($seq);
    }

    /**
     * Active groups for a set of ids, raw rows keyed by SEQ.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function activeByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = DB::connection('oracle')->table(self::TABLE)
            ->whereIn('SEQ', $ids)
            ->where('IS_ACTIVE', 1)
            ->get(['SEQ', 'G_NAME', 'G_NUMBER']);

        $map = [];
        foreach ($rows as $row) {
            $upper = array_change_key_case((array) $row, CASE_UPPER);
            $map[(int) $upper['SEQ']] = $upper;
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function present(array $raw): array
    {
        $row = ArabicEncoding::cleanData(array_change_key_case($raw, CASE_UPPER));

        return [
            'seq' => (int) ($row['SEQ'] ?? 0),
            'code' => $row['CODE'] ?? null,
            'g_name' => $row['G_NAME'] ?? null,
            'g_number' => $row['G_NUMBER'] ?? null,
            'note' => $row['NOTE'] ?? null,
            'is_active' => (int) ($row['IS_ACTIVE'] ?? 0) === 1,
            'acc_no' => $row['ACC_NO'] !== null ? (int) $row['ACC_NO'] : null,
        ];
    }
}
