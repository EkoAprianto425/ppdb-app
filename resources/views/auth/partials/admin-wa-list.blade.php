<div class="space-y-3 max-h-60 overflow-y-auto pr-2 custom-scrollbar">
    @forelse($adminWaNumbers as $admin)
        @php
            $waNumber = preg_replace('/[^0-9]/', '', $admin->whatsapp_number);
            if (str_starts_with($waNumber, '0')) {
                $waNumber = '62' . substr($waNumber, 1);
            }
            $roleName = ucwords(str_replace('_', ' ', $admin->role));
            $roleName = str_replace(['Smp', 'Sma', 'Smk', 'Adm'], ['SMP', 'SMA', 'SMK', 'Administrasi'], $roleName);
        @endphp
        <a href="https://wa.me/{{ $waNumber }}" target="_blank" class="flex items-center gap-3 p-3 rounded-xl border border-amber-900/10 hover:bg-amber-50 hover:border-amber-900/30 transition-all group">
            <div class="w-10 h-10 rounded-full bg-emerald-100 flex items-center justify-center text-emerald-600 group-hover:bg-emerald-500 group-hover:text-white transition-colors">
                <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path fill-rule="evenodd" d="M12 2C6.477 2 2 6.477 2 12c0 1.745.448 3.39 1.226 4.832L2 22l5.342-1.189A9.957 9.957 0 0012 22c5.523 0 10-4.477 10-10S17.523 2 12 2zM9.54 8.784c.15-.333.308-.34.45-.346.136-.006.291-.006.446-.006.155 0 .408-.058.621.408.214.466.738 1.808.806 1.944.068.136.116.292.039.447-.078.155-.117.253-.233.389-.117.136-.253.311-.35.408-.117.117-.243.243-.107.477.136.233.602 1.002 1.293 1.621.886.793 1.63 1.04 1.864 1.157.233.117.37.097.505-.058.136-.155.583-.68.738-.914.155-.233.31-.194.524-.117.214.078 1.36.642 1.593.758.233.117.389.175.447.272.058.097.058.564-.175 1.108-.233.544-1.36 1.069-1.884 1.088-.524.02-1.04-.155-2.914-.894-2.253-.894-3.71-3.187-3.827-3.342-.117-.155-.913-1.224-.913-2.332s.583-1.652.797-1.885c.214-.233.466-.291.622-.291z" clip-rule="evenodd"/></svg>
            </div>
            <div>
                <h4 class="text-sm font-semibold text-amber-950 group-hover:text-amber-700 transition-colors">{{ $admin->name }}</h4>
                <p class="text-xs text-amber-800/70">{{ $roleName }} - {{ $admin->whatsapp_number }}</p>
            </div>
        </a>
    @empty
        <div class="text-center py-6 text-amber-900/50 text-sm">
            Belum ada kontak Admin yang tersedia.
        </div>
    @endforelse
</div>
