<?php

namespace App\Http\Controllers;

use App\Models\BackToWhDetail;
use App\Models\Client;
use App\Models\Inventory;
use App\Models\InventoryHistory;
use App\Models\OutboundDetail;
use App\Models\StorageArea;
use App\Models\StorageBin;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class InventoryController extends Controller
{
    public function index(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $inventory = Inventory::with('bin', 'bin.storageArea', 'bin.storageRak', 'bin.storageLantai', 'inboundDetail.inbound.client', 'pic')
            ->when($request->query('partName'), function ($query) use ($request) {
                return $query->where('part_name', 'like', '%' . $request->query('partName') . '%');
            })
            ->when($request->query('partNumber'), function ($query) use ($request) {
                return $query->where('part_number', 'like', '%' . $request->query('partNumber') . '%');
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                return $query->where('serial_number', 'like', '%' . $request->query('serialNumber') . '%');
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereIn('serial_number', $serialNumbers);
            })
            ->when($request->query('client'), function ($query) use ($request) {
                return $query->where('client_id', $request->query('client'));
            })
            ->when($request->query('status'), function ($query) use ($request) {
                return $query->where('status', 'like', '%' . $request->query('status') . '%');
            })
            ->paginate(10)
            ->appends([
                'partName'      => $request->query('partName'),
                'partNumber'    => $request->query('partNumber'),
                'serialNumber'  => $request->query('serialNumber'),
                'serialNumbers' => $serialNumbers,
                'client'        => $request->query('client'),
                'status'        => $request->query('status'),
            ]);

        $client = Client::all();

        $ids = $inventory->pluck('id');
        $usedIds = OutboundDetail::whereIn('inventory_id', $ids)->pluck('inventory_id')
            ->merge(BackToWhDetail::whereIn('inventory_id', $ids)->pluck('inventory_id'))
            ->unique()->flip();

        $title = 'Inventory List';
        return view('inventory.inventory-list.index', compact('title', 'inventory', 'client', 'usedIds'));
    }

    public function updatePartDescription(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|exists:inventory,id',
            'part_description' => 'nullable|string|max:500',
        ]);

        try {
            $inventory = Inventory::findOrFail($request->post('id'));
            $oldDescription = $inventory->part_description;
            $inventory->update([
                'part_description' => $request->post('part_description'),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Part description updated successfully.',
                'data' => [
                    'old' => $oldDescription,
                    'new' => $inventory->part_description,
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Update Part Description Error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update part description.',
            ], 500);
        }
    }

    public function updateSerialNumber(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|exists:inventory,id',
            'serial_number' => 'required|string|max:255',
        ]);

        $duplicate = Inventory::where('serial_number', $request->post('serial_number'))
            ->where('id', '!=', $request->post('id'))
            ->exists();

        if ($duplicate) {
            return response()->json([
                'status' => false,
                'message' => 'Serial number ' . $request->post('serial_number') . ' is already used by another inventory.',
            ], 422);
        }

        try {
            $inventory = Inventory::findOrFail($request->post('id'));
            $oldSerialNumber = $inventory->serial_number;
            $inventory->update([
                'serial_number' => $request->post('serial_number'),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Serial number updated successfully.',
                'data' => [
                    'old' => $oldSerialNumber,
                    'new' => $inventory->serial_number,
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Update Serial Number Error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update serial number.',
            ], 500);
        }
    }

    public function updateClient(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|exists:inventory,id',
            'client_id' => 'required|integer|exists:client,id',
        ]);

        try {
            $inventory = Inventory::findOrFail($request->post('id'));
            $oldClientId = $inventory->client_id;
            $inventory->update([
                'client_id' => $request->post('client_id'),
            ]);

            $newClient = Client::find($request->post('client_id'));
            $oldClient = Client::find($oldClientId);

            return response()->json([
                'status' => true,
                'message' => 'Client updated successfully.',
                'data' => [
                    'old' => $oldClient?->name ?? '-',
                    'new' => $newClient?->name ?? '-',
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Update Client Error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update client.',
            ], 500);
        }
    }

    public function duplicateSn(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $serialNumber = trim((string) $request->query('serialNumber', ''));

        $inventory = Inventory::with('bin.storageArea', 'bin.storageRak', 'bin.storageLantai', 'client')
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereIn('serial_number', $serialNumbers);
            }, function ($query) use ($serialNumber) {
                return $serialNumber === ''
                    ? $query->whereRaw('1 = 0')
                    : $query->where('serial_number', $serialNumber);
            })
            ->orderBy('serial_number')
            ->orderBy('id')
            ->get();

        $ids = $inventory->pluck('id');

        $usedIds = OutboundDetail::whereIn('inventory_id', $ids)->pluck('inventory_id')
            ->merge(BackToWhDetail::whereIn('inventory_id', $ids)->pluck('inventory_id'))
            ->unique()->flip();

        $snCounts = $inventory->countBy('serial_number');

        $title = 'Duplicate SN';
        return view('inventory.duplicate-sn.index', compact('title', 'inventory', 'usedIds', 'snCounts', 'serialNumbers'));
    }

    public function destroy(Request $request)
    {
        $request->validate([
            'id' => 'nullable|integer',
            'ids' => 'nullable|array',
            'ids.*' => 'integer',
        ]);

        $ids = array_unique(array_filter(array_merge(
            [(int) $request->post('id')],
            array_map('intval', (array) $request->post('ids', []))
        )));

        if (empty($ids)) {
            return response()->json([
                'status' => false,
                'message' => 'No inventory selected.',
            ], 422);
        }

        $inventories = Inventory::whereIn('id', $ids)->get();

        $blocked = OutboundDetail::whereIn('inventory_id', $ids)->pluck('inventory_id')
            ->merge(BackToWhDetail::whereIn('inventory_id', $ids)->pluck('inventory_id'))
            ->unique();

        $deletable = $inventories->whereNotIn('id', $blocked)->pluck('id');

        if ($deletable->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'Cannot delete: selected inventory already has outbound / back to warehouse transaction.',
            ], 422);
        }

        try {
            DB::transaction(function () use ($deletable) {
                InventoryHistory::whereIn('inventory_id', $deletable)->delete();
                Inventory::whereIn('id', $deletable)->delete();
            });

            $message = $deletable->count() . ' inventory deleted successfully.';
            if ($blocked->isNotEmpty()) {
                $message .= ' ' . $blocked->count() . ' skipped (has transaction).';
            }

            return response()->json([
                'status' => true,
                'message' => $message,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Delete Inventory Error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete inventory.',
            ], 500);
        }
    }

    public function history(Request $request): View
    {
        $inventory = Inventory::with('inboundDetail.inbound', 'bin', 'bin.storageArea', 'bin.storageRak', 'bin.storageLantai', 'pic')->where('id', $request->query('id'))->first();
        $history = InventoryHistory::where('inventory_id', $request->query('id'))->get();

        $title = 'Inventory List';
        return view('inventory.inventory-list.history', compact('title', 'inventory', 'history'));
    }

    public function inventoryHistory(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $history = OutboundDetail::with(['inventory.bin.storageArea', 'inventory.bin.storageRak', 'inventory.bin.storageLantai', 'outbound.client'])
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                return $query->whereHas('inventory', function ($q) use ($request) {
                    $q->where('serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
                });
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereHas('inventory', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->latest()
            ->paginate(10)
            ->appends($request->query());

        $title = 'Inventory History';
        return view('inventory.inventory-history.index', compact('title', 'history'));
    }

    public function stockMovement(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $history = InventoryHistory::with('inventory.bin.storageArea', 'inventory.bin.storageRak', 'inventory.bin.storageLantai', 'inventory.inboundDetail.inbound.client')
            ->where('type', 'stock movement')
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                return $query->whereHas('inventory', function ($q) use ($request) {
                    $q->where('serial_number', 'LIKE', '%' . $request->query('serialNumber') . '%');
                });
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereHas('inventory', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->orderBy('created_at', 'desc')
            ->paginate(15)
            ->appends($request->query());

        $title = 'Stock Movement';
        return view('inventory.stock-movement.index', compact('title', 'history'));
    }

    public function cycleCount(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $history = InventoryHistory::with('inventory.bin.storageArea', 'inventory.bin.storageRak', 'inventory.bin.storageLantai', 'inventory.inboundDetail.inbound.client')
            ->when($request->query('serialNumber'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('serial_number', 'like', "%$value%");
                });
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                $query->whereHas('inventory', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->when($request->query('partName'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('part_name', 'like', "%$value%");
                });
            })
            ->when($request->query('client'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('client_id', $value);
                });
            })
            ->when($request->query('type'), function ($query, $value) {
                $query->where('type', 'like', "%$value%");
            })
            ->when($request->query('startDate'), function ($query, $value) {
                $query->where('created_at', '>=', $value . ' 00:00:00');
            })
            ->when($request->query('endDate'), function ($query, $value) {
                $query->where('created_at', '<=', $value . ' 23:59:59');
            })
            ->orderBy('created_at', 'desc')
            ->paginate(15)
            ->appends($request->query());

        $client = Client::all();
        $title = 'Cycle Count';
        return view('inventory.cycle-count.index', compact('title', 'history', 'client'));
    }

    public function cycleCountDownloadExcel(Request $request)
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $spreadsheet = new Spreadsheet();
        $activeWorksheet = $spreadsheet->getActiveSheet();
        $activeWorksheet->setCellValue('A1', 'Date & Time');
        $activeWorksheet->setCellValue('B1', 'Product Name');
        $activeWorksheet->setCellValue('C1', 'Part Number');
        $activeWorksheet->setCellValue('D1', 'Serial Number');
        $activeWorksheet->setCellValue('E1', 'Location');
        $activeWorksheet->setCellValue('F1', 'Type');
        $activeWorksheet->setCellValue('G1', 'Description');
        $activeWorksheet->setCellValue('H1', 'Client');

        $history = InventoryHistory::with([
                'inventory.bin.storageArea',
                'inventory.bin.storageRak',
                'inventory.bin.storageLantai',
                'inventory.client'
            ])
            ->when($request->query('serialNumber'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('serial_number', 'like', "%$value%");
                });
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                $query->whereHas('inventory', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->when($request->query('partName'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('part_name', 'like', "%$value%");
                });
            })
            ->when($request->query('client'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('client_id', $value);
                });
            })
            ->when($request->query('type'), function ($query, $value) {
                $query->where('type', 'like', "%$value%");
            })
            ->when($request->query('startDate'), function ($query, $value) {
                $query->where('created_at', '>=', $value . ' 00:00:00');
            })
            ->when($request->query('endDate'), function ($query, $value) {
                $query->where('created_at', '<=', $value . ' 23:59:59');
            })
            ->orderBy('created_at', 'desc')
            ->get();

        $column = 2;
        foreach ($history as $item) {
            $dateTime = \Carbon\Carbon::parse($item->created_at)->format('d M Y H:i:s');
            $partName = $item->inventory ? $item->inventory->part_name : '-';
            $partNumber = $item->inventory ? $item->inventory->part_number : '-';
            $serialNumber = $item->inventory ? $item->inventory->serial_number : '-';
            
            $location = '-';
            if ($item->inventory && $item->inventory->bin) {
                $location = $item->inventory->bin->storageArea->name . ' - ' . 
                            $item->inventory->bin->storageRak->name . ' - ' . 
                            $item->inventory->bin->storageLantai->name . ' - ' . 
                            $item->inventory->bin->name;
            }
            
            $clientName = ($item->inventory && $item->inventory->client) ? $item->inventory->client->name : '-';

            $activeWorksheet->setCellValue('A' . $column, $dateTime);
            $activeWorksheet->setCellValue('B' . $column, $partName);
            $activeWorksheet->setCellValue('C' . $column, $partNumber);
            $activeWorksheet->setCellValue('D' . $column, $serialNumber);
            $activeWorksheet->setCellValue('E' . $column, $location);
            $activeWorksheet->setCellValue('F' . $column, $item->type);
            $activeWorksheet->setCellValue('G' . $column, $item->description);
            $activeWorksheet->setCellValue('H' . $column, $clientName);

            $column++;
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'Report Cycle Count.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function cycleCountDownloadPDF(Request $request)
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $history = InventoryHistory::with([
                'inventory.bin.storageArea',
                'inventory.bin.storageRak',
                'inventory.bin.storageLantai',
                'inventory.client'
            ])
            ->when($request->query('serialNumber'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('serial_number', 'like', "%$value%");
                });
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                $query->whereHas('inventory', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->when($request->query('partName'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('part_name', 'like', "%$value%");
                });
            })
            ->when($request->query('client'), function ($query, $value) {
                $query->whereHas('inventory', function ($q) use ($value) {
                    $q->where('client_id', $value);
                });
            })
            ->when($request->query('type'), function ($query, $value) {
                $query->where('type', 'like', "%$value%");
            })
            ->when($request->query('startDate'), function ($query, $value) {
                $query->where('created_at', '>=', $value . ' 00:00:00');
            })
            ->when($request->query('endDate'), function ($query, $value) {
                $query->where('created_at', '<=', $value . ' 23:59:59');
            })
            ->orderBy('created_at', 'desc')
            ->get();

        $pdf = Pdf::loadView('pdf.cycle_count', compact('history'))->setPaper('A4', 'landscape');
        $fileName = 'Report Cycle Count.pdf';
        return $pdf->stream($fileName);
    }

    public function create(): View
    {
        $storageArea = StorageArea::all();
        $inventory = Inventory::with(['inboundDetail.inbound.client:id,name', 'bin.storageArea', 'bin.storageRak', 'bin.storageLantai'])
            ->where('qty', '>', 0)
            ->select('id', 'part_name', 'part_number', 'serial_number', 'inbound_detail_id', 'bin_id')
            ->get();

        $title = 'Stock Movement';
        return view('inventory.stock-movement.create', compact('title', 'storageArea', 'inventory'));
    }

    /**
     * @throws Throwable
     */
    public function store(Request $request)
    {
        try {
            DB::beginTransaction();

            $binId = $request->post('bin');
            $products = $request->post('products');

            if (empty($binId) || empty($products)) {
                return response()->json(['status' => false, 'message' => 'Bin or products not selected']);
            }

            foreach ($products as $item) {
                $inventory = Inventory::with('bin.storageArea', 'bin.storageRak', 'bin.storageLantai')->find($item['id']);
                if ($inventory) {
                    $oldLoc = $inventory->bin->storageArea->name . ' - ' . $inventory->bin->storageRak->name . ' - ' . $inventory->bin->storageLantai->name . ' - ' . $inventory->bin->name;

                    $inventory->update(['bin_id' => $binId]);

                    // Refresh to get new location info for history
                    $inventory->refresh();
                    $inventory->load('bin.storageArea', 'bin.storageRak', 'bin.storageLantai');

                    $newLoc = $inventory->bin->storageArea->name . ' - ' . $inventory->bin->storageRak->name . ' - ' . $inventory->bin->storageLantai->name . ' - ' . $inventory->bin->name;

                    InventoryHistory::create([
                        'inventory_id'  => $inventory->id,
                        'type'          => 'stock movement',
                        'description'   => "Moved from [$oldLoc] to [$newLoc]",
                    ]);
                }
            }

            DB::commit();
            return response()->json([
                'status' => true,
            ]);
        } catch (Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => $th->getMessage()
            ]);
        }
    }

    public function downloadExcel(Request $request)
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $spreadsheet = new Spreadsheet();
        $activeWorksheet = $spreadsheet->getActiveSheet();
        $activeWorksheet->setCellValue('A1', 'Storage');
        $activeWorksheet->setCellValue('B1', 'Client');
        $activeWorksheet->setCellValue('C1', 'Part Name');
        $activeWorksheet->setCellValue('D1', 'Part Number');
        $activeWorksheet->setCellValue('E1', 'Serial Number');
        $activeWorksheet->setCellValue('F1', 'Owner Status');
        $activeWorksheet->setCellValue('G1', 'PIC');
        $activeWorksheet->setCellValue('H1', 'Status');
        $activeWorksheet->setCellValue('I1', 'Remarks');

        $inventory = Inventory::with('bin', 'bin.storageArea', 'bin.storageRak', 'bin.storageLantai', 'inboundDetail.inbound.client', 'pic')
            ->whereNot('qty', 0)
            ->when($request->query('partName'), function ($query) use ($request) {
                return $query->where('part_name', 'like', '%' . $request->query('partName') . '%');
            })
            ->when($request->query('partNumber'), function ($query) use ($request) {
                return $query->where('part_number', 'like', '%' . $request->query('partNumber') . '%');
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                return $query->where('serial_number', 'like', '%' . $request->query('serialNumber') . '%');
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereIn('serial_number', $serialNumbers);
            })
            ->when($request->query('client'), function ($query) use ($request) {
                return $query->where('client_id', $request->query('client'));
            })
            ->when($request->query('status'), function ($query) use ($request) {
                return $query->where('status', 'like', '%' . $request->query('status') . '%');
            })
            ->get();

        $column = 2;
        foreach ($inventory as $product) {
            $activeWorksheet->setCellValue('A' . $column, $product->bin->storageArea->name . ' - ' . $product->bin->storageRak->name . ' - ' . $product->bin->storageLantai->name . ' - ' . $product->bin->name);
            $activeWorksheet->setCellValue('B' . $column, $product->inboundDetail->inbound->client->name);
            $activeWorksheet->setCellValue('C' . $column, $product->part_name);
            $activeWorksheet->setCellValue('D' . $column, $product->part_number);
            $activeWorksheet->setCellValue('E' . $column, $product->serial_number);
            $activeWorksheet->setCellValue('F' . $column, $product->inboundDetail->inbound->owner_status);
            $activeWorksheet->setCellValue('G' . $column, $product->pic->name ?? '-');
            $activeWorksheet->setCellValue('H' . $column, $product->status);
            $activeWorksheet->setCellValue('I' . $column, $product->remark);

            $column++;
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'Report Inventory.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadPDF(Request $request)
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $inventory = Inventory::with('bin', 'bin.storageArea', 'bin.storageRak', 'bin.storageLantai', 'inboundDetail.inbound.client', 'pic')
            ->whereNot('qty', 0)
            ->when($request->query('partName'), function ($query) use ($request) {
                return $query->where('part_name', 'like', '%' . $request->query('partName') . '%');
            })
            ->when($request->query('partNumber'), function ($query) use ($request) {
                return $query->where('part_number', 'like', '%' . $request->query('partNumber') . '%');
            })
            ->when($request->query('serialNumber'), function ($query) use ($request) {
                return $query->where('serial_number', 'like', '%' . $request->query('serialNumber') . '%');
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereIn('serial_number', $serialNumbers);
            })
            ->when($request->query('client'), function ($query) use ($request) {
                return $query->where('client_id', $request->query('client'));
            })
            ->when($request->query('status'), function ($query) use ($request) {
                return $query->where('status', 'like', '%' . $request->query('status') . '%');
            })
            ->get();

        $pdf = Pdf::loadView('pdf.inventory', compact('inventory'))->setPaper('A4', 'landscape');
        $fileName = 'Inventory.pdf';
        return $pdf->stream($fileName);
    }

    public function storageInventory(Request $request): View
    {
        $storages = StorageBin::with(['storageArea', 'storageRak', 'storageLantai'])
            ->withCount(['inventory as total_items'])
            ->withSum('inventory as total_qty', 'qty')
            ->having('total_items', '>', 0)
            ->get();

        $title = 'Storage Inventory';
        return view('inventory.storage-inventory.index', compact('title', 'storages'));
    }

    public function storageInventoryDetail(Request $request): View
    {
        $binId = $request->query('bin_id');
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $inventory = Inventory::with(['bin.storageArea', 'bin.storageRak', 'bin.storageLantai', 'client', 'pic'])
            ->where('bin_id', $binId)
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                return $query->whereIn('serial_number', $serialNumbers);
            })
            ->get();

        $title = 'Storage Inventory Detail';
        return view('inventory.storage-inventory.detail', compact('title', 'inventory'));
    }
}
