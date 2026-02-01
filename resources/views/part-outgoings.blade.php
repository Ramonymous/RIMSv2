<?php

use Livewire\Volt\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use App\Models\Outgoing;
use App\Models\Singlepart;
use App\Models\Movement;
use Mary\Traits\Toast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

new #[Layout('components.layouts.app')] #[Title('Pengeluaran Part')] class extends Component {
    use Toast;

    // Modal states
    public bool $showList = true;
    public bool $showConfirmationModal = false;
    public bool $viewModal = false;
    
    // Form fields for adding items
    public ?int $partId = null;
    public ?int $quantity = 1;
    public string $outgoingNumber = '';
    public $dispatchedAt = null;
    public array $partsSearchable = [];
    
    // Basket/items
    public array $items = [];
    
    // Filters
    public string $filterOutgoingNumber = '';
    public string $filterStatus = '';
    
    // View details
    public array $viewOutgoingItems = [];
    public array $viewOutgoingHeader = [];
    
    public function mount(): void
    {
        if (!auth()->user()->can('manage') && !auth()->user()->can('dispatcher')) {
            redirect('/')->with('error', 'Anda tidak memiliki izin untuk mengakses halaman ini.');
            return;
        }

        $this->dispatchedAt = now()->format('Y-m-d\TH:i');
        $this->items = session('outgoing_items', []);
        $this->outgoingNumber = session('outgoing_number', '');
        
        // Generate nomor pengeluaran jika belum ada
        if (empty($this->outgoingNumber)) {
            $this->generatingOutgoingNumber();
        }
    }
    
    private function updateSession(): void
    {
        $currentItems = session('outgoing_items', []);
        $currentNumber = session('outgoing_number', '');
        
        if ($currentItems !== $this->items) {
            session(['outgoing_items' => $this->items]);
        }
        
        if ($currentNumber !== $this->outgoingNumber) {
            session(['outgoing_number' => $this->outgoingNumber]);
        }
    }
    
    // Method untuk generate nomor pengeluaran auto-increment
    public function generatingOutgoingNumber(): void
    {
        $lastOutgoing = Outgoing::latest('id')->first();
        
        $lastNumber = 0;
        if ($lastOutgoing) {
            // Extract numeric part dari outgoing_number
            preg_match('/\d+/', $lastOutgoing->outgoing_number, $matches);
            if (!empty($matches)) {
                $lastNumber = (int)$matches[0];
            }
        }
        
        $newNumber = $lastNumber + 1;
        $datePrefix = 'OUT-' . now()->format('ymd');
        $this->outgoingNumber = $datePrefix . '-' . str_pad($newNumber, 3, '0', STR_PAD_LEFT);
    }
    
    public function addItem(): void
    {
        if (!$this->partId || !$this->quantity || $this->quantity < 1) {
            $this->error('Pilih part dan masukkan quantity yang valid');
            return;
        }
        
        $part = Singlepart::find($this->partId);
        
        if (!$part) {
            $this->error('Part tidak ditemukan');
            return;
        }
        
        // Check stock availability
        $currentStock = $part->stock ?? 0;
        
        if ($currentStock < $this->quantity) {
            $this->error('Stock tidak cukup untuk part ' . $part->part_number . '. Stok tersedia: ' . $currentStock);
            return;
        }
        
        $existingIndex = array_search($this->partId, array_column($this->items, 'part_id'));
        
        if ($existingIndex !== false) {
            // Check if adding more quantity would exceed stock
            $totalQuantity = $this->items[$existingIndex]['quantity'] + $this->quantity;
            if ($currentStock < $totalQuantity) {
                $this->error('Stock tidak cukup untuk penambahan quantity. Stok tersedia: ' . $currentStock);
                return;
            }
            $this->items[$existingIndex]['quantity'] += $this->quantity;
            $this->success("Quantity {$part->part_number} diperbarui");
        } else {
            $this->items[] = [
                'part_id' => $part->id,
                'part_number' => $part->part_number,
                'customer_code' => $part->customer_code,
                'model' => $part->model,
                'variant' => $part->variant,
                'quantity' => $this->quantity,
            ];
            $this->success("Item {$part->part_number} ditambahkan");
        }
        
        $this->reset('partId', 'quantity');
        $this->quantity = 1;
        $this->partsSearchable = [];
        $this->updateSession();
        $this->dispatch('item-added');
    }

    public function search(string $query = ''): void
    {
        $q = trim($query);
        if (strlen($q) < 2) {
            $this->partsSearchable = [];
            return;
        }

        $cacheKey = 'part_search_' . md5(strtolower($q));
        
        $this->partsSearchable = Cache::tags(['part_search'])->remember($cacheKey, now()->addHours(6), function () use ($q) {
            return Singlepart::query()
                ->where('part_number', 'like', "%$q%")
                ->select('id', 'part_number as name')
                ->orderBy('part_number')
                ->limit(10)
                ->get()
                ->toArray();
        });
    }
    
    public function removeItem(int $index): void
    {
        if (isset($this->items[$index])) {
            unset($this->items[$index]);
            $this->items = array_values($this->items);
            $this->updateSession();
        }
    }
    
    public function clearAllItems(): void
    {
        $this->items = [];
        session()->forget('outgoing_items');
        $this->success('Semua item dihapus');
    }
    
    public function updatedItems($value, $key): void
    {
        $parts = explode('.', $key);
        if (count($parts) === 2 && $parts[1] === 'quantity') {
            $index = (int)$parts[0];
            if (isset($this->items[$index])) {
                if ($this->items[$index]['quantity'] < 1) {
                    $this->items[$index]['quantity'] = 1;
                }
            }
        }
        $this->updateSession();
    }
    
    public function submit(): void
    {
        if (empty($this->items)) {
            $this->error('Minimal 1 item harus ditambahkan');
            return;
        }
        
        if (!$this->dispatchedAt) {
            $this->error('Tanggal pengeluaran harus diisi');
            return;
        }
        
        $this->showConfirmationModal = true;
    }
    
    public function saveDraft(): void
    {
        $this->saveOutgoing('draft');
    }
    
    public function saveCompleted(): void
    {
        $this->saveOutgoing('completed');
    }
    
    private function saveOutgoing(string $status): void
    {
        if (empty($this->items)) {
            $this->error('Minimal 1 item harus ditambahkan');
            return;
        }
        
        if (!$this->outgoingNumber) {
            $this->error('Nomor pengeluaran harus diisi');
            return;
        }
        
        try {
            DB::beginTransaction();
            
            // Bulk insert for Outgoing records
            $outgoingsData = array_map(function($item) use ($status) {
                return [
                    'outgoing_number' => $this->outgoingNumber,
                    'part_id' => $item['part_id'],
                    'quantity' => $item['quantity'],
                    'dispatched_by' => auth()->id(),
                    'dispatched_at' => $this->dispatchedAt,
                    'status' => $status,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }, $this->items);
            Outgoing::insert($outgoingsData);

            // Per-item stock/movement logic for completed status
            if ($status === 'completed') {
                foreach ($this->items as $item) {
                    $singlepart = Singlepart::lockForUpdate()->find($item['part_id']);
                    if ($singlepart) {
                        $oldStock = $singlepart->stock;
                        $singlepart->decrement('stock', $item['quantity']);
                        Movement::create([
                            'part_id' => $item['part_id'],
                            'type' => 'out',
                            'pic' => auth()->id(),
                            'qty' => $item['quantity'],
                            'final_qty' => $oldStock - $item['quantity'],
                        ]);
                    }
                }
            }
            
            DB::commit();
            
            $this->success('Pengeluaran berhasil disimpan sebagai ' . ($status === 'draft' ? 'Draft' : 'Selesai') . ' dengan nomor ' . $this->outgoingNumber);
            $this->items = [];
            $this->outgoingNumber = '';
            session()->forget('outgoing_items');
            session()->forget('outgoing_number');
            $this->showConfirmationModal = false;
            $this->showList = true;
            $this->dispatchedAt = now()->format('Y-m-d\TH:i');
            
            // Generate nomor baru setelah berhasil disimpan
            $this->generatingOutgoingNumber();
            
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Pengeluaran save error', [
                'user_id' => auth()->id(),
                'items' => $this->items,
                'outgoing_number' => $this->outgoingNumber,
                'error' => $e->getMessage(),
            ]);
            $this->error('Terjadi kesalahan sistem. Silakan coba lagi atau hubungi administrator.');
        }
    }
    
    public function editDraft(string $outgoingNumber): void
    {
        $outgoings = Outgoing::where('outgoing_number', $outgoingNumber)
            ->with('part')
            ->get();
        
        if ($outgoings->isEmpty()) {
            $this->error('Data pengeluaran tidak ditemukan');
            return;
        }
        
        $first = $outgoings->first();
        
        if ($first->status !== 'draft') {
            $this->error('Hanya pengeluaran berstatus Draft yang dapat diedit');
            return;
        }
        
        $this->items = $outgoings->map(fn($o) => [
            'part_id' => $o->part_id,
            'part_number' => $o->part->part_number,
            'customer_code' => $o->part->customer_code,
            'model' => $o->part->model,
            'variant' => $o->part->variant,
            'quantity' => $o->quantity
        ])->toArray();
        
        $this->outgoingNumber = $outgoingNumber;
        $this->dispatchedAt = $first->dispatched_at->format('Y-m-d\TH:i');
        $this->updateSession();
        
        Outgoing::where('outgoing_number', $outgoingNumber)->delete();
        
        $this->showList = false;
        $this->success('Draft dimuat. Silakan edit dan simpan kembali.');
    }
    
    public function openView(string $outgoingNumber): void
    {
        // Optimasi: Gunakan Eager Loading untuk mencegah N+1
        $outgoings = Outgoing::where('outgoing_number', $outgoingNumber)
            ->with(['part', 'dispatchedBy'])
            ->get();
        
        if ($outgoings->isEmpty()) {
            $this->error('Data pengeluaran tidak ditemukan');
            return;
        }
        
        $first = $outgoings->first();
        
        $this->viewOutgoingHeader = [
            'outgoing_number' => $first->outgoing_number,
            'dispatched_by' => $first->dispatchedBy?->name ?? 'N/A',
            'dispatched_at' => $first->dispatched_at->format('d/m/Y H:i'),
            'status' => $first->status,
        ];
        
        $this->viewOutgoingItems = $outgoings->map(fn($o) => [
            'part_number' => $o->part->part_number,
            'customer_code' => $o->part->customer_code,
            'model' => $o->part->model,
            'variant' => $o->part->variant,
            'quantity' => $o->quantity,
        ])->toArray();
        
        $this->viewModal = true;
    }
    
    public function delete(string $outgoingNumber): void
    {
        $outgoings = Outgoing::where('outgoing_number', $outgoingNumber)->get();
        
        if ($outgoings->isEmpty()) {
            $this->error('Data pengeluaran tidak ditemukan');
            return;
        }
        
        $first = $outgoings->first();
        
        if ($first->status !== 'draft') {
            $this->error('Hanya pengeluaran berstatus Draft yang dapat dihapus');
            return;
        }
        
        try {
            Outgoing::where('outgoing_number', $outgoingNumber)->delete();
            $this->success('Pengeluaran berhasil dihapus');
        } catch (\Exception $e) {
            Log::error('Pengeluaran delete error', [
                'user_id' => auth()->id(),
                'outgoing_number' => $outgoingNumber,
                'error' => $e->getMessage(),
            ]);
            $this->error('Terjadi kesalahan sistem. Silakan coba lagi atau hubungi administrator.');
        }
    }
    
    public function resetFilter(): void
    {
        $this->filterOutgoingNumber = '';
        $this->filterStatus = '';
    }
    
    public function totalItems(): int
    {
        return array_sum(array_column($this->items, 'quantity'));
    }
    
    public function hasItems(): bool
    {
        return !empty($this->items);
    }
    
    public function toggleView(): void
    {
        $this->showList = !$this->showList;
        
        if (!$this->showList) {
            // Load draft dari session
            $this->items = session('outgoing_items', []);
            $this->outgoingNumber = session('outgoing_number', '');
            
            if (empty($this->items)) {
                $this->info('Mulai tambahkan item untuk pengeluaran baru');
            }
        }
    }
    
    public function cancelAndClearDraft(): void
    {
        $this->items = [];
        $this->outgoingNumber = '';
        session()->forget('outgoing_items');
        session()->forget('outgoing_number');
        $this->showList = true;
        $this->dispatchedAt = now()->format('Y-m-d\TH:i');
        $this->generatingOutgoingNumber();
        $this->success('Draft dibatalkan dan dihapus');
    }
    
    // OPTIMASI: Fetch dengan pagination dan filtering
    public function getOutgoingsProperty()
    {
        $rawItems = Outgoing::query()
            ->select('outgoing_number', 'dispatched_at', 'dispatched_by', 'status', 'quantity')
            ->with('dispatchedBy:id,name')
            ->when($this->filterOutgoingNumber, fn($q) => 
                $q->where('outgoing_number', 'like', '%' . $this->filterOutgoingNumber . '%')
            )
            ->when($this->filterStatus, fn($q) => 
                $q->where('status', $this->filterStatus)
            )
            ->latest('dispatched_at');

        return $rawItems->groupBy('outgoing_number')
            ->map(function($group) {
                $first = $group->first();
                return [
                    'outgoing_number' => $first->outgoing_number,
                    'dispatched_by' => $first->dispatchedBy?->name ?? 'N/A',
                    'dispatched_at' => $first->dispatched_at->format('d/m/Y H:i'),
                    'status' => $first->status,
                    'total_quantity' => $group->sum('quantity'),
                    'item_count' => $group->count(),
                ];
            })
            ->values();
    }
    
    public function getPartsOptionsProperty()
    {
        return Cache::remember('parts_options_list', 300, function () {
            return Singlepart::select('id', 'part_number', 'customer_code')->get();
        });
    }
    
    public function with(): array
    {
        return [
            'outgoings' => $this->outgoings,
            'partsOptions' => $this->partsOptions,
        ];
    }
}; ?>

<div class="min-h-screen bg-base-100 dark:bg-base-900">
    @if($showList)
        {{-- List View --}}
        <div class="space-y-6 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-3xl font-bold">Pengeluaran Part</h1>
                <x-button icon="o-plus" class="btn-primary" wire:click="toggleView" label="Tambah Pengeluaran" />
            </div>

            {{-- Filter Section --}}
            <div class="card bg-base-200 dark:bg-base-800 shadow-md">
                <div class="card-body">
                    <h3 class="card-title text-lg mb-4">Filter</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <x-input
                            label="Nomor Pengeluaran"
                            icon="o-magnifying-glass"
                            wire:model.live="filterOutgoingNumber"
                            placeholder="Cari nomor pengeluaran..."
                        />
                        <x-select
                            label="Status"
                            wire:model.live="filterStatus"
                            :options="[
                                ['value' => '', 'label' => 'Semua'],
                                ['value' => 'draft', 'label' => 'Draft'],
                                ['value' => 'completed', 'label' => 'Selesai'],
                            ]"
                        />
                        <div class="flex items-end">
                            <x-button icon="o-arrow-path" class="btn-outline" wire:click="resetFilter" label="Reset Filter" />
                        </div>
                    </div>
                </div>
            </div>

            {{-- Table Section --}}
            <div class="card bg-base-200 dark:bg-base-800 shadow-md">
                <div class="card-body p-0">
                    <div class="overflow-x-auto">
                        <table class="table table-zebra w-full">
                            <thead>
                                <tr class="bg-base-300 dark:bg-base-700">
                                    <th>Nomor Pengeluaran</th>
                                    <th>Tanggal Pengeluaran</th>
                                    <th>Pengeluaran Oleh</th>
                                    <th>Status</th>
                                    <th>Jumlah Item</th>
                                    <th>Total Quantity</th>
                                    <th class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($outgoings as $outgoing)
                                    <tr class="hover:bg-base-300 dark:hover:bg-base-700">
                                        <td class="font-semibold">{{ $outgoing['outgoing_number'] }}</td>
                                        <td>{{ $outgoing['dispatched_at'] }}</td>
                                        <td>{{ $outgoing['dispatched_by'] }}</td>
                                        <td>
                                            <div class="badge {{ $outgoing['status'] === 'completed' ? 'badge-success' : 'badge-warning' }}">
                                                {{ $outgoing['status'] === 'completed' ? 'Selesai' : 'Draft' }}
                                            </div>
                                        </td>
                                        <td>{{ $outgoing['item_count'] }}</td>
                                        <td>{{ $outgoing['total_quantity'] }}</td>
                                        <td class="text-center space-x-2">
                                            <x-button
                                                icon="o-eye"
                                                class="btn-sm btn-ghost"
                                                wire:click="openView('{{ $outgoing['outgoing_number'] }}')"
                                                tooltip="Lihat Detail"
                                            />
                                            @if($outgoing['status'] === 'draft')
                                                <x-button
                                                    icon="o-pencil"
                                                    class="btn-sm btn-ghost"
                                                    wire:click="editDraft('{{ $outgoing['outgoing_number'] }}')"
                                                    tooltip="Edit"
                                                />
                                                <x-button
                                                    icon="o-trash"
                                                    class="btn-sm btn-ghost text-error"
                                                    wire:click="delete('{{ $outgoing['outgoing_number'] }}')"
                                                    tooltip="Hapus"
                                                />
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center py-8 text-gray-500">
                                            Belum ada data pengeluaran
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @else
        {{-- Create/Edit Form View --}}
        <div class="space-y-6 p-4">
            <div class="flex items-center justify-between">
                <h1 class="text-3xl font-bold">{{ empty($items) ? 'Buat Pengeluaran Part Baru' : 'Edit Pengeluaran Part' }}</h1>
                <x-button icon="o-arrow-left" class="btn-outline" wire:click="toggleView" label="Kembali ke Daftar" />
            </div>

            {{-- Form Input Section --}}
            <div class="card bg-base-200 dark:bg-base-800 shadow-md">
                <div class="card-body">
                    <h3 class="card-title text-lg mb-6">Informasi Pengeluaran</h3>
                    
                    {{-- Nomor Pengeluaran Display --}}
                    <div class="mb-6 p-4 bg-base-300 dark:bg-base-700 rounded-lg">
                        <label class="label">
                            <span class="label-text font-semibold">Nomor Pengeluaran</span>
                        </label>
                        <p class="text-2xl font-bold text-primary">{{ $outgoingNumber }}</p>
                        <p class="text-sm text-gray-500">Generated automatically</p>
                    </div>

                    {{-- Tanggal Pengeluaran --}}
                    <div class="mb-6">
                        <x-input
                            type="datetime-local"
                            label="Tanggal Pengeluaran"
                            wire:model="dispatchedAt"
                            required
                        />
                    </div>

                    {{-- Part Search & Add --}}
                    <div class="divider">Tambah Item</div>
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                        <div class="md:col-span-2">
                            <x-input
                                label="Cari Part"
                                icon="o-magnifying-glass"
                                wire:model.live.debounce.300ms="partId"
                                wire:input="search($event->target.value)"
                                placeholder="Ketik nomor part atau customer code..."
                                @if(!empty($partsSearchable))
                                    list="parts-list"
                                @endif
                            />
                            @if(!empty($partsSearchable))
                                <datalist id="parts-list">
                                    @foreach($partsSearchable as $part)
                                        <option value="{{ $part['id'] }}">
                                            {{ $part['part_number'] }} - {{ $part['customer_code'] }}
                                        </option>
                                    @endforeach
                                </datalist>
                            @endif
                        </div>
                        <x-input
                            type="number"
                            label="Quantity"
                            wire:model.number="quantity"
                            min="1"
                            placeholder="1"
                        />
                        <div class="flex items-end">
                            <x-button
                                icon="o-plus"
                                class="btn-primary w-full"
                                wire:click="addItem"
                                label="Tambah Item"
                            />
                        </div>
                    </div>
                </div>
            </div>

            {{-- Items List Section --}}
            @if($hasItems())
                <div class="card bg-base-200 dark:bg-base-800 shadow-md">
                    <div class="card-body">
                        <h3 class="card-title text-lg mb-6">Item Pengeluaran ({{ count($items) }} item)</h3>
                        
                        <div class="overflow-x-auto">
                            <table class="table table-zebra w-full">
                                <thead>
                                    <tr class="bg-base-300 dark:bg-base-700">
                                        <th>No. Part</th>
                                        <th>Customer Code</th>
                                        <th>Model</th>
                                        <th>Variant</th>
                                        <th>Quantity</th>
                                        <th class="text-center">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($items as $index => $item)
                                        <tr class="hover:bg-base-300 dark:hover:bg-base-700" wire:key="item-{{ $index }}">
                                            <td class="font-semibold">{{ $item['part_number'] }}</td>
                                            <td>{{ $item['customer_code'] }}</td>
                                            <td>{{ $item['model'] }}</td>
                                            <td>{{ $item['variant'] }}</td>
                                            <td>
                                                <x-input
                                                    type="number"
                                                    wire:model.number="items.{{ $index }}.quantity"
                                                    min="1"
                                                    class="input-sm w-24"
                                                />
                                            </td>
                                            <td class="text-center">
                                                <x-button
                                                    icon="o-trash"
                                                    class="btn-sm btn-ghost text-error"
                                                    wire:click="removeItem({{ $index }})"
                                                    tooltip="Hapus Item"
                                                />
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-6 flex justify-between items-center p-4 bg-base-300 dark:bg-base-700 rounded-lg">
                            <div>
                                <p class="text-lg font-semibold">Total Item: <span class="text-primary">{{ count($items) }}</span></p>
                                <p class="text-lg font-semibold">Total Quantity: <span class="text-primary">{{ $totalItems() }}</span></p>
                            </div>
                            <x-button
                                icon="o-trash"
                                class="btn-outline btn-error"
                                wire:click="clearAllItems"
                                label="Hapus Semua Item"
                            />
                        </div>
                    </div>
                </div>

                {{-- Action Buttons --}}
                <div class="flex gap-4 justify-end">
                    <x-button
                        icon="o-x-mark"
                        class="btn-outline"
                        wire:click="cancelAndClearDraft"
                        label="Batal"
                    />
                    <x-button
                        icon="o-arrow-down-tray"
                        class="btn-warning"
                        wire:click="saveDraft"
                        label="Simpan sebagai Draft"
                    />
                    <x-button
                        icon="o-check"
                        class="btn-success"
                        wire:click="submit"
                        label="Proses Pengeluaran"
                    />
                </div>
            @endif
        </div>
    @endif

    {{-- Confirmation Modal --}}
    <x-modal wire:model="showConfirmationModal" title="Konfirmasi Pengeluaran" persistent separator class="backdrop-blur-sm">
        <div class="space-y-4">
            <div class="p-4 bg-info/10 rounded-lg text-sm">
                <p class="font-semibold text-info mb-2">📋 Detail Pengeluaran</p>
                <ul class="space-y-1">
                    <li><strong>Nomor Pengeluaran:</strong> {{ $outgoingNumber }}</li>
                    <li><strong>Tanggal:</strong> {{ \Carbon\Carbon::parse($dispatchedAt)->format('d/m/Y H:i') }}</li>
                    <li><strong>Total Item:</strong> {{ count($items) }}</li>
                    <li><strong>Total Quantity:</strong> {{ $totalItems() }}</li>
                </ul>
            </div>

            <div class="alert alert-warning">
                <svg xmlns="http://www.w3.org/2000/svg" class="stroke-current shrink-0 h-6 w-6" fill="none" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4v2m0 4v2M9 21h6a3 3 0 003-3V6a3 3 0 00-3-3H9a3 3 0 00-3 3v12a3 3 0 003 3z" /></svg>
                <span>Apakah Anda yakin ingin memproses pengeluaran ini? Stock akan berkurang otomatis.</span>
            </div>
        </div>
        <x-slot:actions>
            <x-button label="Batal" @click="$wire.showConfirmationModal = false" />
            <x-button label="Ya, Proses" icon="o-check" class="btn-success" wire:click="saveCompleted" />
        </x-slot:actions>
    </x-modal>

    {{-- View Modal --}}
    <x-modal wire:model="viewModal" title="Detail Pengeluaran Part" class="max-w-3xl backdrop-blur-sm">
        <div class="space-y-4">
            {{-- Header Info --}}
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 p-4 bg-base-300 dark:bg-base-700 rounded-lg">
                <div>
                    <p class="text-sm text-gray-500">Nomor Pengeluaran</p>
                    <p class="font-semibold">{{ $viewOutgoingHeader['outgoing_number'] ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500">Pengeluaran Oleh</p>
                    <p class="font-semibold">{{ $viewOutgoingHeader['dispatched_by'] ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500">Tanggal</p>
                    <p class="font-semibold">{{ $viewOutgoingHeader['dispatched_at'] ?? '-' }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500">Status</p>
                    <p class="font-semibold">
                        <span class="badge {{ $viewOutgoingHeader['status'] === 'completed' ? 'badge-success' : 'badge-warning' }}">
                            {{ $viewOutgoingHeader['status'] === 'completed' ? 'Selesai' : 'Draft' }}
                        </span>
                    </p>
                </div>
            </div>

            {{-- Items Table --}}
            <div class="overflow-x-auto">
                <table class="table table-zebra w-full">
                    <thead>
                        <tr class="bg-base-300 dark:bg-base-700">
                            <th>No. Part</th>
                            <th>Customer Code</th>
                            <th>Model</th>
                            <th>Variant</th>
                            <th>Quantity</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($viewOutgoingItems as $item)
                            <tr>
                                <td class="font-semibold">{{ $item['part_number'] }}</td>
                                <td>{{ $item['customer_code'] }}</td>
                                <td>{{ $item['model'] }}</td>
                                <td>{{ $item['variant'] }}</td>
                                <td class="font-semibold">{{ $item['quantity'] }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center py-4 text-gray-500">Tidak ada item</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <x-slot:actions>
            <x-button label="Tutup" @click="$wire.viewModal = false" />
        </x-slot:actions>
    </x-modal>
</div>
