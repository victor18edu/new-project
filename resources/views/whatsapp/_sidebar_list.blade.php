            <ul class="divide-y divide-slate-100">
                @forelse ($contacts as $item)
                    @php($isSelected = $selected?->id === $item->id
                        && (int) ($selectedInstanceId ?? 0) === (int) ($item->conversation_instance_id ?? 0))
                    <li>
                        <a href="{{ route('web.whatsapp.inbox.contact', ['contact' => $item, 'instance_id' => $item->conversation_instance_id]) }}" @class([
                            'block px-4 py-3 transition',
                            'bg-emerald-50' => $isSelected,
                            'hover:bg-slate-50' => ! $isSelected,
                        ])>
                            <div class="flex items-start gap-3">
                                <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-sm font-semibold text-indigo-700">
                                    {{ strtoupper(mb_substr($item->name, 0, 1)) }}
                                </span>

                                <div class="min-w-0 flex-1">
                                    <div class="flex items-baseline justify-between gap-2">
                                        <p class="truncate text-sm font-semibold text-slate-900">{{ $item->name }}</p>
                                        @if ($item->latest_sent_at || $item->latest_created_at)
                                            <time class="shrink-0 text-xs text-slate-400">{{ \Illuminate\Support\Carbon::parse($item->latest_sent_at ?? $item->latest_created_at)->format('d/m H:i') }}</time>
                                        @endif
                                    </div>

                                    <p class="truncate text-xs text-slate-500">
                                        @if ($item->conversation_instance_label)
                                            <span class="font-medium text-indigo-600">{{ $item->conversation_instance_label }}</span>
                                            ·
                                        @endif
                                        {{ $item->company?->trade_name ?? 'Sem empresa' }}
                                        @if ($item->customerCategory)
                                            · {{ $item->customerCategory->name }}
                                        @endif
                                        @if ($item->assignedUser)
                                            · {{ $item->assignedUser->name }}
                                        @endif
                                    </p>

                                    <p class="mt-1 truncate text-sm text-slate-600">
                                        @if ($item->latest_direction === 'outbound')
                                            <span class="text-slate-400">Você:</span>
                                        @endif
                                        {{ $item->latest_body ?: 'Sem mensagens ainda' }}
                                    </p>
                                </div>
                            </div>
                        </a>
                    </li>
                @empty
                    <li class="px-4 py-10 text-center text-sm text-slate-500">
                        Nenhuma conversa encontrada.
                    </li>
                @endforelse
            </ul>

            @if ($contacts->hasPages())
                <div class="border-t border-slate-200 p-3">
                    {{ $contacts->links() }}
                </div>
            @endif
