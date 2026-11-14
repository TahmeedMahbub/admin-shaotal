@forelse ($rows as $r)
  @php([$type, $text] = \App\Http\Controllers\ConfigDataController::describe($r->getRawOriginal('data')))
  <tr>
    <td><div class="fw-semibold">{{ \Illuminate\Support\Str::headline($r->key) }}</div><small class="text-muted"><code class="text-muted">{{ $r->key }}</code></small></td>
    <td><span class="badge bg-label-{{ $type === 'Invalid' ? 'danger' : 'secondary' }}">{{ $type }}</span></td>
    <td class="cfg-value" title="{{ $text }}"><span class="{{ in_array($type, ['List', 'Object'], true) ? 'font-monospace fs-8' : '' }}">{{ $text }}</span></td>
    <td class="text-nowrap">{{ $r->admin?->name ?? '—' }}<br><small class="text-muted">At: {{ $r->modified_at?->format('M d, Y h:i A') ?? '—' }}</small></td>
    <td class="text-end"><a href="{{ route('storefront-config.edit', $r->key) }}" class="btn btn-sm btn-outline-secondary">Edit</a></td>
  </tr>
@empty
  <tr><td colspan="5" class="text-center text-muted py-4">{{ request('q') ? 'No configuration matches “'.request('q').'”.' : 'No configuration found.' }}</td></tr>
@endforelse
