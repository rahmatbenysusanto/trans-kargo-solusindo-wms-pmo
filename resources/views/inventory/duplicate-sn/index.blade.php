@extends('layout.index')
@section('title', 'Duplicate SN')

@section('content')
    <div class="row">
        <div class="col-12">
            <div class="page-title-box d-sm-flex align-items-center justify-content-between">
                <h4 class="mb-sm-0">Duplicate Serial Number</h4>
                <div class="page-title-right">
                    <ol class="breadcrumb m-0">
                        <li class="breadcrumb-item"><a>Inventory</a></li>
                        <li class="breadcrumb-item active">Duplicate SN</li>
                    </ol>
                </div>
            </div>
        </div>

        <div class="col-12 mb-4">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <form action="{{ route('inventory.duplicateSn') }}" method="GET">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label text-muted small text-uppercase fw-bold">Serial Number</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-light"><i class="bx bx-barcode-reader"></i></span>
                                    <input type="text" class="form-control border-light bg-light" name="serialNumber"
                                        value="{{ request()->get('serialNumber') }}" placeholder="Type serial number ...">
                                    <button type="submit" class="btn btn-primary fw-bold">
                                        <i class="bx bx-search align-middle me-1"></i> Search
                                    </button>
                                    <a href="{{ route('inventory.duplicateSn') }}" class="btn btn-soft-danger px-3">
                                        <i class="bx bx-refresh"></i>
                                    </a>
                                </div>
                                <small class="text-muted">Exact match. Use panel below to search multiple SN at once.</small>
                            </div>
                        </div>

                        @include('components.serial-number-multi-search')
                    </form>
                </div>
            </div>
        </div>

        <div class="col-12">
            <div class="card shadow-sm border-0 border-top border-primary border-3">
                <div class="card-header bg-light-subtle py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0">
                        Search Results
                        @if ($inventory->isNotEmpty())
                            <span class="badge bg-primary ms-1">{{ $inventory->count() }} data</span>
                        @endif
                    </h5>
                    <button type="button" class="btn btn-danger fw-bold d-none" id="btn-delete-selected">
                        <i class="bx bx-trash align-middle me-1"></i> Delete Selected (<span id="selected-count">0</span>)
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle table-nowrap mb-0">
                            <thead class="bg-light text-muted">
                                <tr>
                                    <th style="width: 40px;">
                                        <input type="checkbox" class="form-check-input" id="check-all">
                                    </th>
                                    <th>#</th>
                                    <th>Product Details</th>
                                    <th>Serial Number</th>
                                    <th>Location</th>
                                    <th>Client</th>
                                    <th>Status</th>
                                    <th>Qty</th>
                                    <th>Received</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($inventory as $index => $item)
                                    @php
                                        $count = $snCounts[$item->serial_number] ?? 1;
                                        $used = $usedIds->has($item->id);
                                    @endphp
                                    <tr class="{{ $count > 1 ? 'table-warning' : '' }}">
                                        <td>
                                            <input type="checkbox" class="form-check-input row-check"
                                                value="{{ $item->id }}"
                                                data-sn="{{ $item->serial_number }}"
                                                {{ $used ? 'disabled' : '' }}>
                                        </td>
                                        <td class="text-muted">{{ $index + 1 }}</td>
                                        <td>
                                            <h6 class="fs-14 mb-0 text-dark">{{ $item->part_name }}</h6>
                                            <small class="text-muted">PN: {{ $item->part_number }}</small>
                                        </td>
                                        <td>
                                            <code class="text-primary font-monospace fw-medium">{{ $item->serial_number }}</code>
                                            @if ($count > 1)
                                                <span class="badge bg-danger ms-1">{{ $count }}x duplicate</span>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="small fw-medium">
                                                {{ $item->bin?->storageArea?->name ?? '-' }}
                                            </div>
                                            <div class="text-muted" style="font-size: 11px;">
                                                {{ $item->bin?->storageRak?->name }} •
                                                {{ $item->bin?->storageLantai?->name }} •
                                                {{ $item->bin?->name }}
                                            </div>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border">{{ $item->client?->name ?? '-' }}</span>
                                        </td>
                                        <td>
                                            <span class="badge bg-{{ $item->status === 'available' ? 'success' : 'secondary' }}-subtle text-{{ $item->status === 'available' ? 'success' : 'secondary' }}">
                                                {{ ucfirst($item->status) }}
                                            </span>
                                        </td>
                                        <td>{{ $item->qty }}</td>
                                        <td>
                                            <div class="small fw-medium">{{ $item->created_at?->format('d M Y') }}</div>
                                            <small class="text-muted">{{ $item->created_at?->format('H:i') }}</small>
                                        </td>
                                        <td class="text-center">
                                            <a href="{{ route('inbound.inventory.history', ['id' => $item->id]) }}"
                                                class="btn btn-soft-secondary btn-icon btn-sm waves-effect waves-light"
                                                data-bs-toggle="tooltip" title="View History">
                                                <i class="bx bx-history"></i>
                                            </a>
                                            @if ($used)
                                                <button type="button" class="btn btn-soft-secondary btn-icon btn-sm" disabled
                                                    data-bs-toggle="tooltip" title="Has outbound / back-to-wh transaction">
                                                    <i class="bx bx-lock-alt"></i>
                                                </button>
                                            @else
                                                <button type="button"
                                                    class="btn btn-soft-danger btn-icon btn-sm btn-delete-inventory"
                                                    data-id="{{ $item->id }}"
                                                    data-pn="{{ $item->part_number }}"
                                                    data-sn="{{ $item->serial_number }}"
                                                    data-bs-toggle="tooltip" title="Delete">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="10" class="text-center py-5 text-muted">
                                            <div class="avatar-lg mx-auto mb-3">
                                                <div class="avatar-title bg-light text-muted display-5 rounded-circle">
                                                    <i class="bx bx-duplicate"></i>
                                                </div>
                                            </div>
                                            <h5>No data</h5>
                                            <p class="text-muted">Paste serial numbers above, then click Search SNs.</p>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('js')
    <script>
        $(document).ready(function() {
            var csrf = '{{ csrf_token() }}';
            var destroyUrl = '{{ route('inventory.destroy') }}';

            function refreshSelected() {
                var n = $('.row-check:checked').length;
                $('#selected-count').text(n);
                $('#btn-delete-selected').toggleClass('d-none', n === 0);
            }

            $('#check-all').on('change', function() {
                $('.row-check').not(':disabled').prop('checked', this.checked);
                refreshSelected();
            });

            $(document).on('change', '.row-check', refreshSelected);

            function doDelete(ids, labelHtml) {
                Swal.fire({
                    title: 'Delete ' + ids.length + ' inventory?',
                    html: labelHtml +
                        '<br><span class="text-danger small">Data will be permanently deleted. Rows that already have transactions are skipped.</span>',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#d33',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: 'Yes, delete',
                    cancelButtonText: 'Cancel'
                }).then(function(result) {
                    if (!result.isConfirmed) return;

                    $.ajax({
                        url: destroyUrl,
                        method: 'POST',
                        contentType: 'application/json',
                        processData: false,
                        headers: { 'X-CSRF-TOKEN': csrf },
                        data: JSON.stringify({ ids: ids })
                    }).then(function(res) {
                        if (res.status) {
                            Swal.fire({
                                title: 'Deleted!',
                                text: res.message,
                                icon: 'success',
                                timer: 1500,
                                showConfirmButton: false
                            }).then(function() { location.reload(); });
                        } else {
                            Swal.fire({ title: 'Error', text: res.message || 'Delete failed', icon: 'error' });
                        }
                    }).catch(function(err) {
                        Swal.fire({
                            title: 'Cannot Delete',
                            text: err.responseJSON?.message || 'Request failed. Please try again.',
                            icon: 'error'
                        });
                    });
                });
            }

            $(document).on('click', '.btn-delete-inventory', function() {
                var id = $(this).data('id');
                doDelete([id],
                    'PN: <b>' + $(this).data('pn') + '</b><br>SN: <b>' + $(this).data('sn') + '</b>');
            });

            $('#btn-delete-selected').on('click', function() {
                var ids = $('.row-check:checked').map(function() { return $(this).val(); }).get();
                if (!ids.length) return;
                var list = $('.row-check:checked').map(function() {
                    return '<span class="font-monospace">' + $(this).data('sn') + '</span>';
                }).get().join(', ');
                doDelete(ids, '<div class="mb-2">' + list + '</div>');
            });
        });
    </script>
@endsection
