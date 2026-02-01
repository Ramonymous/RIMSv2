<?php

use Illuminate\Support\Facades\Cache;
use Livewire\Volt\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Mary\Traits\Toast;

new #[Layout('components.layouts.app'), Title('Check Location')] class extends Component
{
    use Toast;

    public string $lastScanned = '';
    public bool $isProcessing = false;
    public ?string $scannedPartNumber = null;
    public bool $showConfirmModal = false;

    public function confirmCheckLocation(): void
    {
        if ($this->scannedPartNumber) {
            $this->checkLocation($this->scannedPartNumber);
        }
        
        $this->closeModal();
    }

    public function cancelCheckLocation(): void
    {
        $this->closeModal();
    }

    private function closeModal(): void
    {
        $this->showConfirmModal = false;
        $this->scannedPartNumber = null;
    }

    public function checkLocation(string $partNumber): void
    {
        $this->isProcessing = true;
        
        Cache::put('pick_command', $partNumber, 5);
        $this->lastScanned = $partNumber;

        $this->success(
            title: "Scan berhasil!",
            description: "Melakukan pengecekan untuk {$partNumber}.",
            icon: 'o-magnifying-glass',
            position: 'toast-bottom toast-center'
        );

        $this->isProcessing = false;
    }
};
?>

<div class="min-h-screen bg-base-100 dark:bg-base-900 text-base-content\">

    <!-- HEADER SECTION -->
    <x-header title="Cek Lokasi Part" subtitle="Perhatikan indikator yang menyala & bersuara ketika selesai scan" separator progress-indicator />

    <!-- MAIN GRID CONTAINER -->
    <div 
        x-data="qrScanner($wire)" 
        x-init="init()"
        class="max-w-4xl mx-auto grid grid-cols-1 lg:grid-cols-12 gap-8 items-start"
    >
        <!-- CAMERA VIEWPORT (Left Side / Top) -->
        <div class="lg:col-span-7 relative group">
            <div class="relative aspect-square md:aspect-video lg:aspect-[4/5] overflow-hidden rounded-[2.5rem] border-8 border-white dark:border-slate-800 shadow-2xl bg-black transition-all duration-300">
                <video
                    x-ref="video"
                    class="w-full h-full object-cover"
                    playsinline
                    muted
                ></video>

                <!-- SCANNING OVERLAY UI -->
                <div class="absolute inset-0 z-10 flex flex-col items-center justify-center pointer-events-none bg-black/10">
                    <!-- Target Box -->
                    <div class="relative w-48 h-48 md:w-64 md:h-64 border-2 border-white/20 rounded-[2rem] overflow-hidden backdrop-blur-[1px]">
                        <!-- Corner Brackets -->
                        <div class="absolute top-0 left-0 w-10 h-10 border-t-4 border-l-4 border-primary rounded-tl-xl"></div>
                        <div class="absolute top-0 right-0 w-10 h-10 border-t-4 border-r-4 border-primary rounded-tr-xl"></div>
                        <div class="absolute bottom-0 left-0 w-10 h-10 border-b-4 border-l-4 border-primary rounded-bl-xl"></div>
                        <div class="absolute bottom-0 right-0 w-10 h-10 border-b-4 border-r-4 border-primary rounded-br-xl"></div>
                        
                        <!-- Animated Scan Line -->
                        <div class="absolute w-full h-1 bg-gradient-to-r from-transparent via-primary to-transparent top-0 animate-[scan_2.5s_linear_infinite]"></div>
                    </div>

                    <div class="mt-8 px-6 py-2 bg-black/60 backdrop-blur-xl rounded-full border border-white/20 shadow-xl">
                        <span class="text-[10px] font-bold text-white tracking-[0.2em] uppercase italic">System Ready to Scan</span>
                    </div>
                </div>

                <!-- FLASH EFFECT -->
                <div 
                    x-show="flash" 
                    x-transition.opacity.duration.150ms
                    class="absolute inset-0 bg-white z-20 pointer-events-none"
                    style="display: none;"
                ></div>

                <!-- LOADING OVERLAY -->
                <div x-show="!streamActive" class="absolute inset-0 flex items-center justify-center bg-slate-900 z-30">
                    <div class="flex flex-col items-center gap-4">
                        <span class="loading loading-ring loading-lg text-primary"></span>
                        <p class="text-white text-xs animate-pulse font-bold tracking-widest uppercase">Initializing Camera...</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- INFO PANEL (Right Side / Bottom) -->
        <div class="lg:col-span-5 space-y-6">
            <!-- INSTRUCTIONS CARD -->
            <div class="bg-white dark:bg-slate-800 p-6 rounded-[2rem] shadow-xl border border-white dark:border-slate-700">
                <h2 class="text-sm font-bold text-slate-400 uppercase tracking-widest mb-4">Panduan Cepat</h2>
                <div class="space-y-4">
                    <div class="flex items-start gap-4 text-sm text-slate-600 dark:text-slate-300">
                        <div class="w-6 h-6 rounded-full bg-primary text-white flex items-center justify-center font-bold text-[10px] shrink-0">1</div>
                        <p class="italic">Posisikan QR code tepat di tengah kotak pemindai.</p>
                    </div>
                    <div class="flex items-start gap-4 text-sm text-slate-600 dark:text-slate-300">
                        <div class="w-6 h-6 rounded-full bg-primary text-white flex items-center justify-center font-bold text-[10px] shrink-0">2</div>
                        <p class="italic font-medium">Pastikan pencahayaan cukup dan label tidak kotor.</p>
                    </div>
                </div>
            </div>

            <!-- RECENT SCAN CARD -->
            <div class="transform transition-all duration-700">
                <template x-if="$wire.lastScanned">
                    <div class="bg-primary p-1 rounded-[2.2rem] shadow-2xl animate-in zoom-in-95 duration-300">
                        <div class="bg-white dark:bg-slate-900 p-6 rounded-[2rem] flex items-center gap-5">
                            <div class="w-16 h-16 bg-primary/10 rounded-2xl flex items-center justify-center shrink-0">
                                <x-icon name="o-cpu-chip" class="w-8 h-8 text-primary" />
                            </div>
                            <div class="flex-1 overflow-hidden">
                                <p class="text-[10px] uppercase tracking-widest font-black text-slate-400 mb-1 leading-none">PART NUMBER AKTIF</p>
                                <h3 class="text-2xl font-black text-slate-800 dark:text-white truncate tracking-tight" x-text="$wire.lastScanned"></h3>
                            </div>
                        </div>
                    </div>
                </template>
                
                <template x-if="!$wire.lastScanned">
                    <div class="bg-slate-200/50 dark:bg-slate-800/50 p-10 border-2 border-dashed border-slate-300 dark:border-slate-700 rounded-[2rem] flex flex-col items-center justify-center text-center">
                        <x-icon name="o-hand-raised" class="w-10 h-10 text-slate-300 mb-4" />
                        <p class="text-slate-400 text-sm font-medium italic leading-relaxed uppercase tracking-tighter">System Idle.<br>Waiting for input data...</p>
                    </div>
                </template>
            </div>

            <!-- FOOTER INFO -->
            <div class="flex items-center justify-center gap-2 text-[10px] text-slate-400 font-bold tracking-tighter uppercase italic">
                <span class="w-2 h-2 rounded-full bg-green-500 animate-pulse"></span>
                <span>Automated Recognition v2.1.0</span>
            </div>
        </div>
    </div>

    <!-- STYLE ANIMATION -->
    <style>
        @keyframes scan {
            0% { top: 0%; opacity: 0; }
            15% { opacity: 1; }
            85% { opacity: 1; }
            100% { top: 100%; opacity: 0; }
        }
    </style>

    <!-- CONFIRMATION MODAL -->
    <div x-data="{ 
        open: $wire.entangle('showConfirmModal').live,
        init() {
            this.$watch('open', (value) => {
                if (!value && window.qrScannerInstance) {
                    // Resume scanning when modal closes
                    setTimeout(() => {
                        window.qrScannerInstance?.resumeScanning();
                    }, 100);
                }
            });
        }
    }">
        <dialog 
            x-ref="dialog"
            x-show="open"
            x-init="$watch('open', (value) => { 
                if (value) { 
                    $refs.dialog.showModal(); 
                } else { 
                    $refs.dialog.close(); 
                } 
            })"
            @cancel.prevent="open = false"
            class="modal"
        >
            <div class="modal-box">
                <h3 class="font-bold text-lg mb-4">Konfirmasi Pengecekan Lokasi</h3>
                
                <div class="space-y-4">
                    <p class="text-base-content/70">Apakah Anda ingin mengecek lokasi untuk part berikut?</p>
                    
                    <div class="p-4 bg-primary/10 rounded-lg">
                        <p class="text-sm text-base-content/50">PART NUMBER</p>
                        <p class="text-2xl font-bold text-primary">{{ $scannedPartNumber ?? '-' }}</p>
                    </div>
                </div>

                <div class="modal-action gap-3">
                    <button 
                        type="button" 
                        wire:click="cancelCheckLocation"
                        class="btn btn-ghost"
                    >
                        Batal
                    </button>
                    <button 
                        type="button" 
                        wire:click="confirmCheckLocation"
                        class="btn btn-primary"
                    >
                        Ya, Lanjutkan
                    </button>
                </div>
            </div>
        </dialog>
    </div>

</div>

@push('scripts')    
<script>
// Ensure camera stops on Livewire navigation
document.addEventListener('livewire:navigating', () => {
    if (window.qrScannerInstance) {
        window.qrScannerInstance.stopStream();
        window.qrScannerInstance = null;
    }
});

function qrScanner($wire) {
    return {
        stream: null,
        streamActive: false,
        scanning: true,
        flash: false,

        async init() {
            // Store instance globally using window to avoid redeclaration errors
            window.qrScannerInstance = this;
            
            // Wait for DOM, but check if we are still on the page
            setTimeout(async () => {
                if (!this.$el.isConnected) return; // Abort if user already navigated away

                try {
                    const constraints = {
                        video: { 
                            facingMode: 'environment',
                            width: { ideal: 1280 },
                            height: { ideal: 720 }
                        }
                    };

                    this.stream = await navigator.mediaDevices.getUserMedia(constraints);

                    // Re-check: Did the user navigate away during the permission prompt?
                    if (!this.$refs.video || !this.$el.isConnected) {
                        this.stopStream();
                        return;
                    }

                    this.$refs.video.srcObject = this.stream;
                    this.$refs.video.setAttribute('playsinline', true);
                    
                    try {
                        await this.$refs.video.play();
                        this.streamActive = true;
                        this.scanning = true;
                        requestAnimationFrame(() => this.scan());
                    } catch (playError) {
                        // Check if it's just a navigation interruption
                        if (playError.name !== 'AbortError') {
                            console.warn('Playback error:', playError);
                        }
                    }
                } catch (e) {
                    console.error('Camera Access Error:', e);
                    $wire.error('Izin kamera ditolak atau tidak ditemukan.');
                }
            }, 300);
        },

        // This is called automatically by Alpine when the element is removed
        destroy() {
            this.stopStream();
            window.qrScannerInstance = null;
        },

        stopStream() {
            this.scanning = false;
            if (this.stream) {
                this.stream.getTracks().forEach(track => {
                    track.stop();
                    console.log('Camera track stopped');
                });
                this.stream = null;
            }
        },

        resumeScanning() {
            console.log('Resuming scan...');
            if (this.streamActive && this.$refs.video) {
                this.scanning = true;
                requestAnimationFrame(() => this.scan());
            }
        },

        async scan() {
            // Safety check: stop scanning if DOM is gone
            if (!this.scanning || !this.streamActive || !this.$refs.video) return;

            const video = this.$refs.video;

            if (video.readyState !== video.HAVE_ENOUGH_DATA) {
                return requestAnimationFrame(() => this.scan());
            }

            const canvas = document.createElement('canvas');
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;

            const ctx = canvas.getContext('2d', { alpha: false });
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

            const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
            const qr = jsQR(imageData.data, canvas.width, canvas.height, {
                inversionAttempts: "dontInvert",
            });

            if (qr?.data) {
                console.log('QR detected:', qr.data);
                this.scanning = false;
                this.flash = true;
                setTimeout(() => this.flash = false, 150);

                if (window.navigator.vibrate) window.navigator.vibrate(80);

                // Set the scanned part and show confirmation modal
                await $wire.set('scannedPartNumber', qr.data);
                await $wire.set('showConfirmModal', true);
                
                return;
            }

            requestAnimationFrame(() => this.scan());
        }
    }
}
</script>
@endpush