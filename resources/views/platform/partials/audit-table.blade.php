{{--
    Audit entries table, shared by the audit log page and the Super Admin
    dashboard. Expects $entries (AuditLog models, newest first), $caption and
    $emptyMessage.

    People are shown by the name snapshot stored in the entry (as it was when
    the action was recorded), never by their current name or email address.
    Details are shown only through AuditLog::displayedDetails(): fixed labels
    for allowlisted keys, never the stored JSON. Every value is escaped.
--}}
@if ($entries->isEmpty())
    <div class="card sg-empty-state" data-audit-empty>
        <div class="card-body">
            <p class="mb-0">{{ $emptyMessage }}</p>
        </div>
    </div>
@else
    <div class="card sg-card-accent">
        <div class="table-responsive">
            <table class="table align-middle mb-0" data-audit-table>
                <caption class="visually-hidden">{{ $caption }}</caption>
                <thead class="table-light">
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Actor</th>
                        <th scope="col">Action</th>
                        <th scope="col">Target account</th>
                        <th scope="col">Details</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($entries as $entry)
                        <tr data-audit-entry="{{ $entry->id }}">
                            <td class="text-nowrap">
                                <time datetime="{{ $entry->occurred_at->toIso8601String() }}">{{ $entry->occurred_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s') }}</time>
                            </td>
                            <td>
                                @if ($entry->actor_source === App\Enums\AuditActorSource::Console)
                                    {{ App\Enums\AuditActorSource::Console->label() }}
                                @else
                                    {{ $entry->actor_name ?? 'Unknown account' }}
                                @endif
                            </td>
                            <td>{{ $entry->action->label() }}</td>
                            <td>
                                @if (! $entry->action->targetsAccount())
                                    <span class="text-body-secondary">Not applicable</span>
                                @else
                                    {{ $entry->target_name ?? 'Unknown account' }}
                                @endif
                            </td>
                            <td>
                                @php($details = $entry->displayedDetails())
                                @if ($details === [])
                                    <span class="text-body-secondary">None</span>
                                @else
                                    <ul class="list-unstyled small mb-0">
                                        @foreach ($details as $detail)
                                            <li><span class="text-body-secondary">{{ $detail['label'] }}:</span> {{ $detail['value'] }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
