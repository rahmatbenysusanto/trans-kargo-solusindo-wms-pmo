<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Inbound;
use App\Models\InboundDetail;
use App\Models\Inventory;
use App\Models\InventoryHistory;
use App\Models\Pic;
use App\Models\Product;
use App\Models\StorageArea;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Carbon\Carbon;
use Throwable;

class InboundController extends Controller
{
    public function index(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $inbound = Inbound::with('client', 'user', 'pic')
            ->when($request->query('number'), function ($query, $value) {
                $query->where('number', $value);
            })
            ->when($request->query('ownership'), function ($query, $value) {
                $query->where('ownership_status', $value);
            })
            ->when($request->query('inbound_type'), function ($query, $value) {
                $query->where('inbound_type', $value);
            })
            ->when($request->query('received'), function ($query, $value) {
                $query->whereDate('received_at', $value);
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                $query->whereHas('inboundDetail', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->whereHas('client', function ($query) use ($request) {
                if ($request->query('client') != null) {
                    $query->where('name', $request->query('client'));
                }
            })
            ->latest()
            ->paginate(10)
            ->appends([
                'number'        => $request->query('number'),
                'ownership'     => $request->query('ownership'),
                'inbound_type'  => $request->query('inbound_type'),
                'received'      => $request->query('received'),
                'client'        => $request->query('client'),
                'serialNumbers' => $serialNumbers,
            ]);

        $title = 'Purchase Order';
        return view('inbound.purchaseOrder.index', compact('title', 'inbound'));
    }

    public function detail(Request $request): View
    {
        $inbound = Inbound::with('pic')->where('number', $request->query('number'))->first();
        $inboundDetail = InboundDetail::where('inbound_id', $inbound->id)->get();

        $title = 'Purchase Order';
        return view('inbound.purchaseOrder.detail', compact('title', 'inbound', 'inboundDetail'));
    }

    public function edit(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        $inbound = Inbound::with('pic')->where('number', $request->query('number'))->first();

        if (!$inbound) {
            return redirect()->route('inbound.receiving.index')->with('error', 'Inbound record not found.');
        }

        if (!in_array($inbound->status, ['new', 'open', 'close'])) {
            return redirect()->route('inbound.receiving.index')->with('error', 'Only records with status "new", "open", or "close" can be edited.');
        }

        $inboundDetail = InboundDetail::where('inbound_id', $inbound->id)->get();
        $client = Client::all();
        $pic = Pic::all();

        $title = 'Edit Purchase Order';
        return view('inbound.purchaseOrder.edit', compact('title', 'inbound', 'inboundDetail', 'client', 'pic'));
    }

    public function create(): View
    {
        $client = Client::all();
        $pic = Pic::all();

        $title = 'Purchase Order';
        return view('inbound.purchaseOrder.create', compact('title', 'client', 'pic'));
    }

    public function bulkImport(): View
    {
        session()->forget('bulk_import_data');
        $title = 'Bulk Import Receiving';
        return view('inbound.purchaseOrder.bulk-import', compact('title'));
    }

    public function bulkImportPreview(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls'
        ]);

        try {
            $file = $request->file('file');
            $spreadsheet = IOFactory::load($file->getRealPath());
            $worksheet = $spreadsheet->getActiveSheet();
            $rows = $worksheet->toArray();

            // Read header row (row 0) and build column index mapping
            $headers = $rows[0] ?? [];
            $columnMap = $this->buildColumnMap($headers);

            // Skip header (row 1)
            $data = array_slice($rows, 1);

            $groups = [];

            foreach ($data as $row) {
                // Get column indices from the header map
                $clientCol = $columnMap['client'] ?? 6;     // "By" or "By Client"
                $dateCol    = $columnMap['date'] ?? 1;
                $pnCol      = $columnMap['part_name'] ?? 2;
                $snCol      = $columnMap['serial_number'] ?? 3;
                $siteCol    = $columnMap['site'] ?? 4;
                $picCol     = $columnMap['pic'] ?? 5;
                $awbCol     = $columnMap['awb'] ?? 7;
                $remarksCol = $columnMap['remarks'] ?? 8;
                $descCol    = $columnMap['part_description'] ?? 9;

                $clientName = $row[$clientCol] ?? null;
                $dateRaw    = $row[$dateCol] ?? null;

                if (empty($dateRaw) || empty($clientName)) continue; // Need Date and Client

                // Handle Date
                if (is_numeric($dateRaw)) {
                    $receivedAt = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($dateRaw)->format('Y-m-d');
                } else {
                    try {
                        $receivedAt = Carbon::parse($dateRaw)->format('Y-m-d');
                    } catch (\Exception $e) {
                        $receivedAt = now()->format('Y-m-d');
                    }
                }

                $partName = $row[$pnCol] ?? '-';
                $sn = $row[$snCol] ?? '-';
                $site = $row[$siteCol] ?? '';
                $picName = $row[$picCol] ?? 'System';
                $awb = $row[$awbCol] ?? '';
                $remarks = $row[$remarksCol] ?? '';
                $partDescription = $row[$descCol] ?? '';

                // Group only by Date, Site Location, and PIC as requested
                $groupKey = "{$receivedAt}|{$picName}|{$site}";

                if (!isset($groups[$groupKey])) {
                    $groups[$groupKey] = [
                        'received_at' => $receivedAt,
                        'client_name' => $clientName,
                        'pic_name' => $picName,
                        'site_location' => $site,
                        'awb' => $awb,
                        'products' => []
                    ];
                }

                $groups[$groupKey]['products'][] = [
                    'part_name' => $partName,
                    'sn' => $sn,
                    'part_description' => $partDescription,
                    'remarks' => $remarks
                ];
            }

            if (empty($groups)) {
                return redirect()->back()->with('error', 'No valid data found in the uploaded file.');
            }

            // Store in session for confirmation
            session(['bulk_import_data' => $groups]);

            $title = 'Bulk Import Preview';
            return view('inbound.purchaseOrder.bulk-import', compact('title', 'groups'));
        } catch (Throwable $e) {
            Log::error('Bulk Import Preview Error: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error during bulk import preview: ' . $e->getMessage());
        }
    }

    public function bulkImportConfirm(Request $request)
    {
        $groups = session('bulk_import_data');

        if (!$groups) {
            return redirect()->route('inbound.receiving.bulkImport')->with('error', 'No data found to process. Please upload the file again.');
        }

        try {
            DB::beginTransaction();

            foreach ($groups as $group) {
                // Find or Create Client
                $client = Client::firstOrCreate(['name' => $group['client_name']]);

                // Find or Create PIC
                $pic = Pic::firstOrCreate(['name' => $group['pic_name']]);

                // Create Inbound
                $inbound = Inbound::create([
                    'number'        => $this->inboundNumber(),
                    'client_id'     => $client->id,
                    'pic_id'        => $pic->id,
                    'site_location' => $group['site_location'],
                    'inbound_type'  => 'Relocation',
                    'owner_status'  => 'Milik Client',
                    'quantity'      => count($group['products']),
                    'status'        => 'new',
                    'remarks'       => $group['awb'] ? 'AWB: ' . $group['awb'] : 'Bulk Import from Master',
                    'received_at'   => $group['received_at'],
                    'created_by'    => 1 // Default Admin
                ]);

                foreach ($group['products'] as $item) {
                    $product = Product::firstOrCreate(['part_name' => $item['part_name']]);

                    InboundDetail::create([
                        'inbound_id'    => $inbound->id,
                        'product_id'    => $product->id,
                        'qty'           => 1,
                        'qty_pa'        => 0,
                        'part_name'     => $item['part_name'],
                        'part_number'   => $item['part_name'],
                        'part_description' => $item['part_description'] ?? null,
                        'serial_number' => $item['sn'],
                        'condition'     => 'Good',
                        'remarks'       => $item['remarks']
                    ]);
                }
            }

            DB::commit();

            // Clear session data
            session()->forget('bulk_import_data');

            return redirect()->route('inbound.receiving.index')->with('success', 'Bulk import processed successfully. ' . count($groups) . ' Inbound transactions created.');
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('Bulk Import Confirm Error: ' . $e->getMessage());
            return redirect()->route('inbound.receiving.bulkImport')->with('error', 'Error during bulk import processing: ' . $e->getMessage());
        }
    }

    /**
     * Build a column index map from the header row.
     * Supports flexible header names like "By" or "By Client" for client column.
     */
    private function buildColumnMap(array $headers): array
    {
        $map = [];

        foreach ($headers as $index => $header) {
            $normalized = strtolower(trim((string) $header));

            // Client column: "By", "By Client", "Client"
            if (in_array($normalized, ['by', 'by client', 'client'], true)) {
                $map['client'] = $index;
            }
            // Date column
            elseif (in_array($normalized, ['date', 'date in', 'received at', 'received_at', 'tanggal'], true)) {
                $map['date'] = $index;
            }
            // Part Name / PN#
            elseif (in_array($normalized, ['pn#', 'pn', 'part name', 'part_name', 'material'], true)) {
                $map['part_name'] = $index;
            }
            // Serial Number / SN#
            elseif (in_array($normalized, ['sn#', 'sn', 'serial number', 'serial_number', 's/n'], true)) {
                $map['serial_number'] = $index;
            }
            // Site / Location
            elseif (in_array($normalized, ['alokasi dari site', 'site', 'site location', 'location', 'lokasi'], true)) {
                $map['site'] = $index;
            }
            // PIC
            elseif (in_array($normalized, ['pic', 'pic name', 'pic_name', 'penanggung jawab'], true)) {
                $map['pic'] = $index;
            }
            // AWB
            elseif (in_array($normalized, ['awb', 'awb#', 'airway bill'], true)) {
                $map['awb'] = $index;
            }
            // Remarks
            elseif (in_array($normalized, ['remarks', 'remark', 'keterangan', 'notes'], true)) {
                $map['remarks'] = $index;
            }
            // Part Description
            elseif (in_array($normalized, ['part description', 'part_description', 'description', 'desc', 'deskripsi'], true)) {
                $map['part_description'] = $index;
            }
        }

        return $map;
    }

    private function inboundNumber()
    {
        $prefix = 'INB-' . date('Ym') . '-';

        $last = Inbound::where('number', 'like', $prefix . '%')
            ->orderBy('number', 'desc')
            ->first();

        $nextNumber = $last ? str_pad((int)substr($last->number, -4) + 1, 4, '0', STR_PAD_LEFT) : '0001';

        return $prefix . $nextNumber;
    }

    /**
     * @throws Throwable
     */
    public function store(Request $request)
    {
        try {
            DB::beginTransaction();

            $inbound = Inbound::create([
                'number'        => $this->inboundNumber(),
                'client_id'     => $request->post('client'),
                'pic_id'        => $request->post('pic'),
                'site_location' => $request->post('siteLocation'),
                'inbound_type'  => $request->post('inboundType'),
                'owner_status'  => $request->post('ownershipStatus'),
                'quantity'      => count($request->post('products')),
                'status'        => 'new',
                'remarks'       => $request->post('remarks'),
                'received_at'   => $request->post('receivingDate'),
                'created_by'    => 1
            ]);

            foreach ($request->post('products') as $product) {
                $checkProduct = Product::where('part_name', $product['partName'])->first();
                if ($checkProduct != null) {
                    $productId = $checkProduct->id;
                } else {
                    $createProduct = Product::create([
                        'part_name' => $product['partName'],
                        'part_description' => $product['partDescription'] ?? null
                    ]);
                    $productId = $createProduct->id;
                }

                InboundDetail::create([
                    'inbound_id'    => $inbound->id,
                    'product_id'    => $productId,
                    'qty'           => 1,
                    'qty_pa'        => 0,
                    'part_name'     => $product['partName'],
                    'part_number'   => $product['partNumber'],
                    'part_description' => $product['partDescription'] ?? null,
                    'serial_number' => $product['serialNumber'],
                    'condition'     => $product['condition'] ?? null,
                    'manufacture_date'  => $product['manufactureDate'] ?? null,
                    'warranty_end_date' => $product['warrantyEndDate'] ?? null,
                    'eos_date'          => $product['eosDate'] ?? null,
                    'remarks'           => $product['remarks'] ?? null,
                ]);
            }

            DB::commit();
            return response()->json([
                'status' => true
            ]);
        } catch (Throwable $e) {
            DB::rollBack();
            Log::info($e->getMessage());
            return response()->json([
                'status' => false
            ]);
        }
    }

    /**
     * @throws Throwable
     */
    public function update(Request $request)
    {
        $inbound = Inbound::find($request->post('inbound_id'));

        if (!$inbound) {
            return response()->json(['status' => false, 'message' => 'Record not found.']);
        }

        if (!in_array($inbound->status, ['new', 'open', 'close'])) {
            return response()->json(['status' => false, 'message' => 'Cannot edit a record with this status.']);
        }

        try {
            DB::beginTransaction();

            // Update header fields (preserve number, created_by, status)
            $inbound->update([
                'client_id'     => $request->post('client'),
                'pic_id'        => $request->post('pic'),
                'site_location' => $request->post('siteLocation'),
                'inbound_type'  => $request->post('inboundType'),
                'owner_status'  => $request->post('ownershipStatus'),
                'remarks'       => $request->post('remarks'),
                'received_at'   => $request->post('receivingDate'),
            ]);

            // Check if any products have been put away
            $hasPutAway = InboundDetail::where('inbound_id', $inbound->id)
                ->where('qty_pa', '>', 0)
                ->exists();

            if (!$hasPutAway) {
                // Safe to update products: delete old + re-insert new
                $inbound->update(['quantity' => count($request->post('products'))]);

                InboundDetail::where('inbound_id', $inbound->id)->delete();

                foreach ($request->post('products') as $product) {
                    $checkProduct = Product::where('part_name', $product['partName'])->first();
                    if ($checkProduct != null) {
                        $productId = $checkProduct->id;
                    } else {
                        $createProduct = Product::create([
                            'part_name'        => $product['partName'],
                            'part_description' => $product['partDescription'] ?? null
                        ]);
                        $productId = $createProduct->id;
                    }

                    InboundDetail::create([
                        'inbound_id'         => $inbound->id,
                        'product_id'         => $productId,
                        'qty'                => 1,
                        'qty_pa'             => 0,
                        'part_name'          => $product['partName'],
                        'part_number'        => $product['partNumber'],
                        'part_description'   => $product['partDescription'] ?? null,
                        'serial_number'      => $product['serialNumber'],
                        'condition'          => $product['condition'] ?? null,
                        'manufacture_date'   => $product['manufactureDate'] ?? null,
                        'warranty_end_date'  => $product['warrantyEndDate'] ?? null,
                        'eos_date'           => $product['eosDate'] ?? null,
                        'remarks'            => $product['remarks'] ?? null,
                    ]);
                }
            }

            DB::commit();
            return response()->json(['status' => true]);
        } catch (Throwable $e) {
            DB::rollBack();
            Log::info($e->getMessage());
            return response()->json(['status' => false, 'message' => $e->getMessage()]);
        }
    }

    public function changeStatus(Request $request)
    {
        $inbound = Inbound::where('number', $request->post('number'))->first();
        if (!$inbound) {
            return response()->json(['status' => false, 'message' => 'Record not found.']);
        }

        $newStatus = $request->post('status');
        if ($newStatus === 'cancel') {
            if (!in_array($inbound->status, ['new', 'open'])) {
                return response()->json(['status' => false, 'message' => 'Only new or open receiving can be cancelled.']);
            }
            $hasPutAway = InboundDetail::where('inbound_id', $inbound->id)->where('qty_pa', '>', 0)->exists();
            if ($hasPutAway) {
                return response()->json(['status' => false, 'message' => 'Cannot cancel receiving with existing put away items.']);
            }
        }

        $inbound->update(['status' => $newStatus]);

        return response()->json(['status' => true]);
    }

    public function putAway(Request $request): View
    {
        $serialNumbers = collect($request->query('serialNumbers', []))
            ->map(fn($s) => trim($s))->filter()->unique()->values()->all();

        $inbound = Inbound::with('client', 'user')
            ->when($request->query('number'), function ($query, $value) {
                $query->where('number', $value);
            })
            ->when($request->query('ownership'), function ($query, $value) {
                $query->where('ownership_status', $value);
            })
            ->when($request->query('inbound_type'), function ($query, $value) {
                $query->where('inbound_type', $value);
            })
            ->when($request->query('received'), function ($query, $value) {
                $query->whereDate('received_at', $value);
            })
            ->when($serialNumbers, function ($query) use ($serialNumbers) {
                $query->whereHas('inboundDetail', function ($q) use ($serialNumbers) {
                    $q->whereIn('serial_number', $serialNumbers);
                });
            })
            ->whereHas('client', function ($query) use ($request) {
                if ($request->query('client') != null) {
                    $query->where('name', $request->query('client'));
                }
            })
            ->where('status', 'open')
            ->latest()
            ->paginate(10)
            ->appends([
                'number'        => $request->query('number'),
                'ownership'     => $request->query('ownership'),
                'inbound_type'  => $request->query('inbound_type'),
                'received'      => $request->query('received'),
                'client'        => $request->query('client'),
                'serialNumbers' => $serialNumbers,
            ]);

        $title = 'Put Away';
        return view('inbound.put-away.index', compact('title', 'inbound'));
    }

    public function putAwayDetail(Request $request): View
    {
        $inbound = Inbound::with('client', 'user')->where('number', $request->query('number'))->first();
        $inboundDetail = InboundDetail::with('inventory.bin.storageArea', 'inventory.bin.storageRak', 'inventory.bin.storageLantai')
            ->where('inbound_id', $inbound->id)
            ->get();

        $title = 'Put Away';
        return view('inbound.put-away.detail', compact('title', 'inbound', 'inboundDetail'));
    }

    public function putAwayProcess(Request $request): View
    {
        $inbound = Inbound::with('client')->where('number', $request->query('number'))->first();
        $inboundDetail = InboundDetail::where('inbound_id', $inbound->id)->where('qty_pa', 0)->get();
        $storageArea = StorageArea::all();

        $title = 'Put Away';
        return view('inbound.put-away.process', compact('title', 'inbound', 'inboundDetail', 'storageArea'));
    }

    /**
     * @throws Throwable
     */
    public function putAwayStore(Request $request)
    {
        try {
            DB::beginTransaction();

            foreach ($request->post('productPA') as $product) {
                InboundDetail::where('id', $product['id'])->update([
                    'qty_pa'    => 1
                ]);

                $inboundDetail = InboundDetail::find($product['id']);

                // One serial number may only have one active inventory row
                if (Inventory::where('serial_number', $inboundDetail->serial_number)->where('qty', '>', 0)->exists()) {
                    DB::rollBack();
                    return response()->json([
                        'status'  => false,
                        'message' => 'Serial number ' . $inboundDetail->serial_number . ' already exists in inventory.',
                    ]);
                }

                $inbound = Inbound::find($inboundDetail->inbound_id);
                $inventory = Inventory::create([
                    'product_id'        => $inboundDetail->product_id,
                    'client_id'         => $inbound->client_id,
                    'inbound_detail_id' => $inboundDetail->id,
                    'bin_id'            => $request->post('binId'),
                    'qty'               => 1,
                    'status'            => 'available',
                    'part_name'         => $inboundDetail->part_name,
                    'part_number'       => $inboundDetail->part_number,
                    'part_description'  => $inboundDetail->part_description,
                    'serial_number'     => $inboundDetail->serial_number,
                    'manufacture_date'  => $inboundDetail->manufacture_date,
                    'warranty_end_date' => $inboundDetail->warranty_end_date,
                    'eos_date'          => $inboundDetail->eos_date,
                    'pic_id'            => $inbound->pic_id,
                    'pic'               => '',
                    'condition'         => 'good',
                    'remark'            => $inboundDetail->remarks,
                ]);

                InventoryHistory::create([
                    'inventory_id'      => $inventory->id,
                    'type'              => 'inbound',
                    'description'       => 'Inbound Process',
                ]);
            }

            // Cek apakah semua product sudah di PA
            $checkPO = InboundDetail::where('inbound_id', $request->post('inboundId'))->where('qty_pa', 0)->count();
            if ($checkPO == 0) {
                Inbound::where('id', $request->post('inboundId'))->update([
                    'status' => 'close'
                ]);
            }

            DB::commit();
            return response()->json([
                'status' => true
            ]);
        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json([
                'status' => false
            ]);
        }
    }

    public function downloadExcel(Request $request)
    {
        $inbound = Inbound::with('client', 'user')->where('id', $request->query('id'))->first();
        $inboundDetail = InboundDetail::where('inbound_id', $request->query('id'))->get();

        $spreadsheet = new Spreadsheet();
        $activeWorksheet = $spreadsheet->getActiveSheet();
        $activeWorksheet->setCellValue('A1', 'Number');
        $activeWorksheet->setCellValue('A2', 'Client');
        $activeWorksheet->setCellValue('A3', 'Site Location');
        $activeWorksheet->setCellValue('A4', 'Inbound Type');
        $activeWorksheet->setCellValue('A5', 'Owner Status');
        $activeWorksheet->setCellValue('A6', 'PIC');
        $activeWorksheet->setCellValue('A7', 'Date');

        $activeWorksheet->setCellValue('B1', $inbound->number);
        $activeWorksheet->setCellValue('B2', $inbound->client->name);
        $activeWorksheet->setCellValue('B3', $inbound->site_location);
        $activeWorksheet->setCellValue('B4', $inbound->inbound_type);
        $activeWorksheet->setCellValue('B5', $inbound->owner_status);
        $activeWorksheet->setCellValue('B6', $inbound->pic->name ?? '-');
        $activeWorksheet->setCellValue('B7', $inbound->created_at);

        $activeWorksheet->setCellValue('A9', 'Part Name');
        $activeWorksheet->setCellValue('B9', 'Part Number');
        $activeWorksheet->setCellValue('C9', 'Part Description');
        $activeWorksheet->setCellValue('D9', 'Serial Number');
        $activeWorksheet->setCellValue('E9', 'Condition');
        $activeWorksheet->setCellValue('F9', 'Manufacture Date');
        $activeWorksheet->setCellValue('G9', 'Warranty End Date');
        $activeWorksheet->setCellValue('H9', 'EOS Date');

        $column = 10;
        foreach ($inboundDetail as $product) {
            $activeWorksheet->setCellValue('A' . $column, $product->part_name);
            $activeWorksheet->setCellValue('B' . $column, $product->part_number);
            $activeWorksheet->setCellValue('C' . $column, $product->part_description);
            $activeWorksheet->setCellValue('D' . $column, $product->serial_number);
            $activeWorksheet->setCellValue('E' . $column, $product->condition);
            $activeWorksheet->setCellValue('F' . $column, $product->manufacture_date);
            $activeWorksheet->setCellValue('G' . $column, $product->warranty_end_date);
            $activeWorksheet->setCellValue('H' . $column, $product->eos_date);

            $column++;
        }

        $fileName = 'Inbound ' . $inbound->number . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadPDF(Request $request)
    {
        $inbound = Inbound::with('client', 'user')->where('id', $request->query('id'))->first();
        $inboundDetail = InboundDetail::where('inbound_id', $request->query('id'))->get();

        $pdf = Pdf::loadView('pdf.inbound', compact('inbound', 'inboundDetail'))->setPaper('A4', 'landscape');
        $fileName = 'Inbound ' . $inbound->number . '.pdf';
        return $pdf->stream($fileName);
    }
}
