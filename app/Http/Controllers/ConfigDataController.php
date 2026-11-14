<?php

namespace App\Http\Controllers;

use App\Models\ConfigData;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Generic key/value editor for config_data (read directly by the storefront). Any snake_case key can be added; there is
 * no list of known keys here and no delete: rows the storefront relies on must always stay.
 */
class ConfigDataController extends Controller
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/';

    public function index(Request $request)
    {
        $tableMissing = ! Schema::hasTable('config_data');
        // No pagination: every row is listed. Search matches the key and the stored JSON text (arrays/objects included).
        $rows = $tableMissing ? collect() : ConfigData::with('admin:id,name')
            ->when(trim((string) $request->q), function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('key', 'like', $like)->orWhereRaw('CAST(`data` AS CHAR) LIKE ?', [$like]));
            })
            ->orderBy('key')->get(['id', 'key', 'data', 'modified_by', 'modified_at']);

        if ($request->ajax() && $request->boolean('partial')) {
            return view('config-data._rows', ['rows' => $rows]);
        }

        return view('config-data.index', ['rows' => $rows, 'tableMissing' => $tableMissing]);
    }

    public function create()
    {
        return view('config-data.form', ['row' => null]);
    }

    public function store(Request $request)
    {
        $request->validate(['key' => ['required', 'string', 'max:100', 'regex:'.self::KEY_PATTERN], 'data' => ['required', 'string']], [
            'key.regex' => 'Use lowercase snake_case, e.g. contact_email.',
        ]);
        $key = $request->input('key');
        $json = $this->json($request->input('data'));

        if (ConfigData::where('key', $key)->exists()) {
            throw ValidationException::withMessages(['key' => 'This key already exists. Edit it from the list instead; existing values are never overwritten.']);
        }
        try {
            ConfigData::create(['key' => $key, 'data' => $json, 'modified_by' => auth('admin')->id(), 'modified_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['key' => 'This key already exists.']);
        }

        return redirect()->route('storefront-config.index')->with('success', "Configuration “{$key}” added.");
    }

    public function edit(string $key)
    {
        return view('config-data.form', ['row' => $this->find($key)]);
    }

    public function update(Request $request, string $key)
    {
        $this->find($key);
        $request->validate(['data' => ['required', 'string']]); // the key itself can never change
        $json = $this->json($request->input('data'));

        DB::transaction(function () use ($key, $json) {
            ConfigData::where('key', $key)->lockForUpdate()->firstOrFail();
            ConfigData::where('key', $key)->update(['data' => $json, 'modified_by' => auth('admin')->id(), 'modified_at' => now()]);
        });

        return redirect()->route('storefront-config.index')->with('success', "Configuration “{$key}” updated.");
    }

    /** Strict JSON only (string, number, boolean, null, array, object). Invalid text is rejected, never turned into a string. */
    private function json(string $text): string
    {
        $text = trim($text);
        try {
            json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ValidationException::withMessages(['data' => 'Not valid JSON ('.$e->getMessage().'). Strings need double quotes, e.g. "info@example.com".']);
        }

        return $text;
    }

    private function find(string $key): ConfigData
    {
        abort_unless(Schema::hasTable('config_data'), 404);

        return ConfigData::with('admin:id,name')->where('key', $key)->firstOrFail();
    }

    /** Readable one-line preview of a stored value. */
    public static function preview(?string $raw, int $limit = 120): array
    {
        $v = json_decode((string) $raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['invalid', 'Invalid JSON'];
        }
        $text = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return [get_debug_type($v), mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text];
    }

    /** Listing cell data: [type label, readable preview (strings as text, others compact JSON)]. */
    public static function describe(?string $raw, int $limit = 300): array
    {
        $v = json_decode((string) $raw);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['Invalid', 'Invalid JSON'];
        }
        $type = match (true) {
            is_string($v) => 'String', is_int($v) || is_float($v) => 'Number', is_bool($v) => 'Boolean',
            $v === null => 'Null', is_array($v) => 'List', default => 'Object',
        };
        $text = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return [$type, mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text];
    }
}
