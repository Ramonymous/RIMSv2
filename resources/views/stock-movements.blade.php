<?php

use Livewire\Volt\Component;
use App\Models\Movement;
use App\Models\Singlepart;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;

new
#[Layout('components.layouts.app')]
#[Title('Stock Movements')]
class extends Component {
    public int $perPage = 20;

    // --- FILTERS ---
    public string $filterPartNumber = '';
    public string $filterType = '';
    public string $filterPic = '';
    public string $filterStartDate = '';
    public string $filterEndDate = '';

    public array $headers = [];

    // --- REVISION STATE (Variabel untuk fitur Edit) ---
    public bool $showEditModal = false;
    public ?Movement $editingMovement = null;
    
    #[Validate('required|integer|min:1')]
    public $revisedQty; 
    
    #[Validate('required|string|min:5|max:255')]
    public $revisionNote; 

    public function mount(): void
    {
        // Default filter date ke bulan berjalan
        if (empty($this->filterStartDate)) {
            $this->filterStartDate = now()->startOfMonth()->format('Y-m-d');
        }
        if (empty($this->filterEndDate)) {
            $this->filterEndDate = now()->endOfMonth()->format('Y-m-d');
        }

        $this->headers = [
            ['key' => 'id', 'label' => '#', 'class' => 'w-1'],
            ['key' => 'part_number', 'label' => 'Part Number'],
            ['key' => 'model', 'label' => 'Model'],
            ['key' => 'variant', 'label' => 'Variant'],
            ['key' => 'type', 'label' => 'Type'],
            ['key' => 'acted_by', 'label' => 'Acted By'],
            ['key' => 'qty', 'label' => 'Qty'], // Qty Aktif
            ['key' => 'final_qty', 'label' => 'Final Qty'], // Snapshot Saldo
            ['key' => 'created_at', 'label' => 'Date'],
            ['key' => 'actions', 'label' => 'Action', 'sortable' => false], // Kolom Edit
        ];
    }

    #[Computed]
    public function getMovementsProperty()
    {
        return Movement::query()
            ->with(['part:id,part_number,model,variant', 'user:id,name'])
            ->when($this->filterPartNumber, fn($q) => $q->whereHas('part', fn($pq) => $pq->where('part_number', 'like', '%' . $this->filterPartNumber . '%')))
            ->when($this->filterType, fn($q) => $q->where('type', $this->filterType))
            ->when($this->filterPic, fn($q) => $q->whereHas('user', fn($uq) => $uq->where('name', 'like', '%' . $this->filterPic . '%')))
            ->when($this->filterStartDate, fn($q) => $q->whereDate('created_at', '>=', $this->filterStartDate))
            ->when($this->filterEndDate, fn($q) => $q->whereDate('created_at', '<=', $this->filterEndDate))
            ->latest() 
            ->paginate($this->perPage);
    }

    // --- LOGIC UTAMA REVISI ---

    public function edit(int $id)
    {
        // Load data yang akan diedit
        $this->editingMovement = Movement::with('part')->findOrFail($id);
        
        // Isi form dengan data saat ini
        $this->revisedQty = $this->editingMovement->qty;
        $this->revisionNote = ''; // Reset note agar user mengisi alasan baru
        
        $this->showEditModal = true;
    }

    public function updateMovement()
    {
        $this->validate();

        if (!$this->editingMovement) {
            return;
        }

        // DB Transaction: Mencegah data korup jika terjadi error di tengah proses
        DB::transaction(function () {
            // 1. Lock Record: Mencegah user lain mengedit data yang sama bersamaan
            $movement = Movement::where('id', $this->editingMovement->id)->lockForUpdate()->first();
            $part = Singlepart::where('id', $movement->part_id)->lockForUpdate()->first();

            $oldQty = $movement->qty;
            $newQty = (int) $this->revisedQty;

            // Jika tidak ada perubahan angka, batalkan.
            if ($oldQty === $newQty) {
                $this->showEditModal = false;
                return;
            }

            // 2. Hitung Delta (Selisih)
            $delta = $newQty - $oldQty;

            // 3. Update Stock Master (Singlepart) & Final Qty Movement berdasarkan Delta
            if ($movement->type === 'in') {
                // IN: Jika revisi naik (ex: 10 jadi 15), stock harus naik (+5).
                // increment otomatis menangani nilai negatif (jika delta -5, stock berkurang).
                $part->increment('stock', $delta);
                
                // Update final_qty juga agar sinkron dengan revisi ini
                $movement->final_qty += $delta; 
            } elseif ($movement->type === 'out') {
                // OUT: Jika revisi naik (ex: keluar 10 jadi keluar 15), stock harus turun (-5).
                // Kita decrement sebesar delta positif.
                $part->decrement('stock', $delta);

                // Update final_qty (kebalikan dari IN, jika keluar makin banyak, sisa makin sedikit)
                $movement->final_qty -= $delta;
            }

            // 4. Update History Movement (Audit Trail)
            // Jika ini revisi pertama, simpan qty asli ke 'original_qty'
            if (is_null($movement->original_qty)) {
                $movement->original_qty = $oldQty;
            }

            $movement->qty = $newQty;
            $movement->revision_note = $this->revisionNote;
            $movement->revised_at = now();
            $movement->revised_by = Auth::id(); // User yang login saat ini
            $movement->is_revised = true;
            
            $movement->save();
        });

        // Feedback ke UI
        $this->dispatch('toast-success', message: 'Stock revised & inventory adjusted.');
        $this->showEditModal = false;
        $this->reset(['revisedQty', 'revisionNote', 'editingMovement']);
    }

    // --- END LOGIC REVISI ---

    public function downloadReport()
    {
        $fileName = 'stock-movement-report-' . now()->format('Y-m-d-His') . '.xlsx';
        
        // Copy parameter filter ke variabel lokal untuk closure Excel
        $filterPartNumber = $this->filterPartNumber;
        $filterType = $this->filterType;
        $filterPic = $this->filterPic;
        $filterStartDate = $this->filterStartDate;
        $filterEndDate = $this->filterEndDate;
        
        return Excel::download(new class($filterPartNumber, $filterType, $filterPic, $filterStartDate, $filterEndDate) implements \Maatwebsite\Excel\Concerns\WithMultipleSheets {
            public function __construct(private $filterPartNumber, private $filterType, private $filterPic, private $filterStartDate, private $filterEndDate) {}

            public function sheets(): array
            {
                return [
                    // Sheet 1: Current Stock Snapshot
                    new class($this->filterPartNumber, $this->filterType, $this->filterPic, $this->filterStartDate, $this->filterEndDate) implements \Maatwebsite\Excel\Concerns\FromCollection, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles {
                        public function __construct(private $filterPartNumber, private $filterType, private $filterPic, private $filterStartDate, private $filterEndDate) {}
                        public function collection() {
                            return Singlepart::query()->select('part_number', 'part_name', 'customer_code', 'supplier_code', 'model', 'variant', 'stock')->orderBy('part_number')->get();
                        }
                        public function headings(): array { return ['Part Number', 'Part Name', 'Customer Code', 'Supplier Code', 'Model', 'Variant', 'Stock']; }
                        public function title(): string { return 'Stock Master'; }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet) { return []; }
                    },
                    // Sheet 2: Movements History
                    new class($this->filterPartNumber, $this->filterType, $this->filterPic, $this->filterStartDate, $this->filterEndDate) implements \Maatwebsite\Excel\Concerns\FromCollection, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles {
                        public function __construct(private $filterPartNumber, private $filterType, private $filterPic, private $filterStartDate, private $filterEndDate) {}
                        public function collection() {
                            return Movement::query()
                                ->with(['part', 'user'])
                                ->when($this->filterPartNumber, fn($q) => $q->whereHas('part', fn($pq) => $pq->where('part_number', 'like', '%' . $this->filterPartNumber . '%')))
                                ->when($this->filterType, fn($q) => $q->where('type', $this->filterType))
                                ->when($this->filterPic, fn($q) => $q->whereHas('user', fn($uq) => $uq->where('name', 'like', '%' . $this->filterPic . '%')))
                                ->when($this->filterStartDate, fn($q) => $q->whereDate('created_at', '>=', $this->filterStartDate))
                                ->when($this->filterEndDate, fn($q) => $q->whereDate('created_at', '<=', $this->filterEndDate))
                                ->latest()
                                ->get()
                                ->map(fn($mv) => [
                                    'part_number' => $mv->part->part_number ?? 'N/A',
                                    'model' => $mv->part->model ?? '-',
                                    'type' => strtoupper($mv->type),
                                    'acted_by' => $mv->user->name ?? 'Unknown',
                                    // Tambahkan penanda jika data hasil revisi di Excel
                                    'qty' => ($mv->type === 'in' ? '+' : '-') . $mv->qty . ($mv->is_revised ? ' (Rev)' : ''),
                                    'final_qty' => $mv->final_qty,
                                    'revision_note' => $mv->revision_note, // Tambahkan kolom note di report
                                    'created_at' => $mv->created_at->format('d/m/Y H:i'),
                                ]);
                        }
                        public function headings(): array { return ['Part Number', 'Model', 'Type', 'Acted By', 'Qty', 'Final Qty', 'Revision Note', 'Date']; }
                        public function title(): string { return 'Movements Log'; }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet) { return []; }
                    },
                ];
            }
        }, $fileName);
    }

    public function with(): array
    {
        return [
            'movements' => $this->movements,
        ];
    }
};
?>

<div class="bg-base-100 dark:bg-base-900">
    {{-- HEADER --}}
    <x-header title="Stock Movements" subtitle="Track all stock in/out movements" separator progress-indicator>
        <x-slot:actions>
            <x-button label="Download Report" icon="o-arrow-down-tray" wire:click="downloadReport" class="btn-primary h-12 min-h-12" spinner="downloadReport" />
        </x-slot:actions>
    </x-header>

    {{-- FILTERS --}}
    <x-card shadow class="bg-base-50 dark:bg-base-800/80 border border-base-200 dark:border-base-700 rounded-2xl m-4">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            <x-input placeholder="Search Part Number..." wire:model.live="filterPartNumber" icon="o-magnifying-glass" class="bg-base-100 dark:bg-base-700 border-base-300 dark:border-base-600 h-12" />
            <x-select wire:model.live="filterType" placeholder="All Types" :options="[
                ['id' => 'in', 'name' => 'In'],
                ['id' => 'out', 'name' => 'Out']
            ]" class="bg-base-100 dark:bg-base-700 border-base-300 dark:border-base-600" />
            <x-input placeholder="Search PIC..." wire:model.live="filterPic" icon="o-magnifying-glass" class="bg-base-100 dark:bg-base-700 border-base-300 dark:border-base-600 h-12" />
            <x-input type="date" wire:model.live="filterStartDate" label="Start Date" class="bg-base-100 dark:bg-base-700 border-base-300 dark:border-base-600 h-12" />
            <x-input type="date" wire:model.live="filterEndDate" label="End Date" class="bg-base-100 dark:bg-base-700 border-base-300 dark:border-base-600 h-12" />
            <div class="flex items-end">
                <x-button label="Reset Filters" icon="o-x-mark" class="btn-outline w-full h-12" wire:click="$set('filterPartNumber', ''); $set('filterType', ''); $set('filterPic', ''); $set('filterStartDate', ''); $set('filterEndDate', '');" />
            </div>
        </div>
    </x-card>

    {{-- MOVEMENTS TABLE --}}
    <x-card shadow class="bg-base-50 dark:bg-base-800/80 border border-base-200 dark:border-base-700 rounded-2xl m-4">
        <x-table :headers="$headers" :rows="$movements" with-pagination per-page="perPage" :per-page-values="[10,20,50,100]">
            @scope('cell_part_number', $movement)
                <div class="flex items-center gap-2">
                    <span class="font-mono text-sm text-base-content dark:text-base-100">{{ $movement->part->part_number ?? 'N/A' }}</span>
                    @if($movement->is_revised)
                        {{-- Badge Revised --}}
                        <span class="badge badge-warning badge-xs" title="Revised by user #{{ $movement->revised_by }}">Rev</span>
                    @endif
                </div>
            @endscope

            @scope('cell_model', $movement)
                <span class="text-sm text-base-content/80 dark:text-base-400">{{ $movement->part->model ?? '-' }}</span>
            @endscope

            @scope('cell_variant', $movement)
                <span class="text-sm text-base-content/80 dark:text-base-400">{{ $movement->part->variant ?? '-' }}</span>
            @endscope

            @scope('cell_type', $movement)
                <span class="badge {{ $movement->type === 'in' ? 'badge-success' : 'badge-error' }} badge-sm">
                    {{ strtoupper($movement->type) }}
                </span>
            @endscope

            @scope('cell_acted_by', $movement)
                <span class="text-sm text-base-content/80 dark:text-base-400">{{ $movement->user->name ?? 'Unknown' }}</span>
            @endscope

            @scope('cell_qty', $movement)
                <div class="flex flex-col">
                    {{-- Qty Baru/Aktif --}}
                    <span class="font-semibold {{ $movement->type === 'in' ? 'text-success dark:text-success/80' : 'text-error dark:text-error/80' }}">
                        {{ $movement->type === 'in' ? '+' : '-' }}{{ $movement->qty }}
                    </span>
                    {{-- Qty Lama (Dicoret) --}}
                    @if($movement->original_qty)
                        <span class="text-[10px] text-base-content/50 line-through decoration-base-content/50" title="Original Value">
                            was {{ $movement->type === 'in' ? '+' : '-' }}{{ $movement->original_qty }}
                        </span>
                    @endif
                </div>
            @endscope

            @scope('cell_final_qty', $movement)
                <span class="font-mono text-sm text-base-content dark:text-base-100">{{ $movement->final_qty }}</span>
            @endscope

            @scope('cell_created_at', $movement)
                <div class="flex flex-col">
                    <span class="text-xs text-base-content/60 dark:text-base-500">{{ $movement->created_at->format('d/m/Y H:i') }}</span>
                    @if($movement->is_revised)
                        <span class="text-[10px] text-warning truncate max-w-[100px]" title="{{ $movement->revision_note }}">
                            Edited: {{ \Carbon\Carbon::parse($movement->revised_at)->format('d/m H:i') }}
                        </span>
                    @endif
                </div>
            @endscope

            {{-- ACTION COLUMN (TOMBOL EDIT) --}}
            @scope('cell_actions', $movement)
                <x-button icon="o-pencil-square" class="btn-ghost btn-sm text-base-content/60 hover:text-primary" 
                    wire:click="edit({{ $movement->id }})" />
            @endscope
        </x-table>
    </x-card>

    {{-- EDIT MODAL --}}
    <x-modal wire:model="showEditModal" title="Revise Stock Movement" separator>
        @if($editingMovement)
            <div class="space-y-4">
                {{-- Info Block --}}
                <div class="bg-base-200 p-3 rounded-lg text-sm grid grid-cols-2 gap-2">
                    <div class="text-base-content/60">Part Number:</div>
                    <div class="font-mono font-bold">{{ $editingMovement->part->part_number }}</div>
                    
                    <div class="text-base-content/60">Type:</div>
                    <div class="{{ $editingMovement->type === 'in' ? 'text-success' : 'text-error' }} font-bold uppercase">
                        {{ $editingMovement->type }}
                    </div>

                    <div class="text-base-content/60">Current Qty:</div>
                    <div>{{ $editingMovement->qty }}</div>
                </div>

                {{-- Form Input --}}
                <x-form wire:submit="updateMovement">
                    <x-input label="Revised Quantity" wire:model="revisedQty" type="number" min="1" 
                        hint="Masukkan jumlah AKTUAL yang benar. Stok master akan otomatis menyesuaikan." />
                    
                    <x-textarea label="Revision Note / Reason" wire:model="revisionNote" rows="2" 
                        placeholder="Contoh: Salah input data, barang reject saat sorting..." required />

                    <x-slot:actions>
                        <x-button label="Cancel" @click="$wire.showEditModal = false" />
                        <x-button label="Save Revision" class="btn-primary" type="submit" spinner="updateMovement" />
                    </x-slot:actions>
                </x-form>
            </div>
        @endif
    </x-modal>
</div>