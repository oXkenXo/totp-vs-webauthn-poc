@if ($logs->isEmpty())
    <p class="text-sm text-gray-400">Belum ada riwayat login.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-xs uppercase text-gray-400">
                <tr>
                    <th class="py-2 pr-4">Waktu</th>
                    <th class="py-2 pr-4">Metode</th>
                    <th class="py-2 pr-4">Status</th>
                    <th class="py-2 pr-4">Durasi</th>
                    <th class="py-2 pr-4">IP</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @foreach ($logs as $log)
                    <tr>
                        <td class="py-2 pr-4 text-gray-600">{{ $log->created_at->format('d M Y H:i:s') }}</td>
                        <td class="py-2 pr-4 uppercase">{{ $log->method }}</td>
                        <td class="py-2 pr-4">
                            <span @class([
                                'rounded px-2 py-0.5 text-xs font-medium',
                                'bg-green-100 text-green-700' => $log->status === 'success',
                                'bg-red-100 text-red-700' => $log->status === 'failed',
                            ])>{{ $log->status }}</span>
                            @if ($log->detail)
                                <span class="ml-1 text-xs text-gray-400">{{ $log->detail }}</span>
                            @endif
                            @if ($log->scenario)
                                <span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800">{{ $log->scenario }}</span>
                            @endif
                            @if ($log->ber !== null)
                                <span class="ml-1 text-xs text-gray-500">BER {{ number_format($log->ber * 100, 1) }}% ({{ $log->bit_errors }}/{{ $log->code_length }})</span>
                            @endif
                        </td>
                        <td class="py-2 pr-4 text-gray-600">
                            {{ ($log->total_ms ?? $log->duration_ms) ? ($log->total_ms ?? $log->duration_ms).' ms' : '-' }}
                            @if ($log->total_ms && $log->duration_ms && $log->total_ms !== $log->duration_ms)
                                <span class="block text-xs text-gray-400">pindai {{ $log->duration_ms }} ms</span>
                            @endif
                        </td>
                        <td class="py-2 pr-4 text-gray-400">{{ $log->ip_address }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
