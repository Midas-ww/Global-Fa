<?php

namespace App\Services\GlobalFinance;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class ChunkedUploadService
{
    public const MAX_TOTAL_BYTES = 262144000; // 250 MB

    public const STALE_TTL_SECONDS = 7200; // 2 jam

    /**
     * Simpan potongan file dan gabungkan otomatis saat potongan terakhir diterima.
     *
     * @return array{completed: bool, upload_id: string, filename: string, chunk_index: int, total_chunks: int, size?: int}
     */
    public function handleChunk(
        int $userId,
        string $uploadId,
        string $rawFilename,
        int $chunkIndex,
        int $totalChunks,
        int $totalSize,
        UploadedFile $chunkFile
    ): array {
        if (! Str::isUuid($uploadId)) {
            throw new \InvalidArgumentException('Identitas upload tidak valid.');
        }

        if ($chunkIndex < 0 || $totalChunks < 1 || $chunkIndex >= $totalChunks) {
            throw new \InvalidArgumentException('Indeks potongan file tidak valid.');
        }

        if ($totalSize < 1 || $totalSize > self::MAX_TOTAL_BYTES) {
            throw new \InvalidArgumentException('Ukuran total file melebihi batas maksimal 250 MB.');
        }

        $safeFilename = $this->sanitizeFilename($rawFilename);
        $ext = strtolower(pathinfo($safeFilename, PATHINFO_EXTENSION));
        if (! in_array($ext, ['xlsx', 'xls', 'xlsm', 'csv', 'zip'], true)) {
            throw new \InvalidArgumentException('Ekstensi file tidak didukung untuk upload bertahap.');
        }

        if ($chunkIndex === 0) {
            $this->purgeStaleUploads();
        }

        $dir = $this->uploadDirectory($userId, $uploadId);
        File::ensureDirectoryExists($dir);

        $metaPath = $dir.DIRECTORY_SEPARATOR.'meta.json';
        if (File::exists($metaPath)) {
            $meta = json_decode((string) File::get($metaPath), true);
            if (! is_array($meta)
                || (int) ($meta['total_chunks'] ?? -1) !== $totalChunks
                || (int) ($meta['total_size'] ?? -1) !== $totalSize
                || (int) ($meta['user_id'] ?? -1) !== $userId
            ) {
                throw new \InvalidArgumentException('Metadata potongan tidak cocok dengan sesi upload awal.');
            }
        } else {
            File::put($metaPath, (string) json_encode([
                'user_id' => $userId,
                'filename' => $safeFilename,
                'total_chunks' => $totalChunks,
                'total_size' => $totalSize,
                'assembled' => false,
                'created_at' => time(),
            ]));
        }

        $partPath = $dir.DIRECTORY_SEPARATOR."chunk_{$chunkIndex}.part";
        $in = fopen($chunkFile->getRealPath(), 'rb');
        $out = fopen($partPath, 'wb');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            throw new \RuntimeException("Gagal menulis potongan file ke-{$chunkIndex}.");
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        if (! $this->allChunksExist($dir, $totalChunks)) {
            return [
                'completed' => false,
                'upload_id' => $uploadId,
                'filename' => $safeFilename,
                'chunk_index' => $chunkIndex,
                'total_chunks' => $totalChunks,
            ];
        }

        $assembledPath = $dir.DIRECTORY_SEPARATOR.'assembled_'.$safeFilename;
        $this->assembleChunks($dir, $assembledPath, $totalChunks, $totalSize, $ext);

        File::put($metaPath, (string) json_encode([
            'user_id' => $userId,
            'filename' => $safeFilename,
            'total_chunks' => $totalChunks,
            'total_size' => $totalSize,
            'assembled' => true,
            'assembled_path' => $assembledPath,
            'created_at' => time(),
        ]));

        return [
            'completed' => true,
            'upload_id' => $uploadId,
            'filename' => $safeFilename,
            'chunk_index' => $chunkIndex,
            'total_chunks' => $totalChunks,
            'size' => $totalSize,
        ];
    }

    /**
     * Ambil path file hasil gabungan bertahap milik user yang terverifikasi.
     *
     * @return array{path: string, name: string, upload_id: string}
     */
    public function resolveAssembledFile(int $userId, string $uploadId): array
    {
        if (! Str::isUuid($uploadId)) {
            throw new \InvalidArgumentException('Identitas chunk upload tidak valid.');
        }

        $dir = $this->uploadDirectory($userId, $uploadId);
        $metaPath = $dir.DIRECTORY_SEPARATOR.'meta.json';
        if (! File::exists($metaPath)) {
            throw new \RuntimeException('File hasil upload bertahap tidak ditemukan atau sudah kedaluwarsa. Silakan upload ulang.');
        }

        $meta = json_decode((string) File::get($metaPath), true);
        if (! is_array($meta)
            || empty($meta['assembled'])
            || (int) ($meta['user_id'] ?? -1) !== $userId
        ) {
            throw new \RuntimeException('File upload bertahap belum lengkap atau bukan milik sesi Anda.');
        }

        $assembledPath = (string) ($meta['assembled_path'] ?? '');
        $expectedSize = (int) ($meta['total_size'] ?? 0);
        if ($assembledPath === '' || ! File::exists($assembledPath) || filesize($assembledPath) !== $expectedSize) {
            $this->cleanupUpload($userId, $uploadId);
            throw new \RuntimeException('Integritas ukuran file hasil gabungan gagal diverifikasi. Silakan upload ulang.');
        }

        return [
            'path' => $assembledPath,
            'name' => (string) ($meta['filename'] ?? 'uploaded.xlsx'),
            'upload_id' => $uploadId,
        ];
    }

    /**
     * Hapus direktori sementara milik sebuah sesi upload bertahap.
     */
    public function cleanupUpload(int $userId, string $uploadId): void
    {
        if (! Str::isUuid($uploadId)) {
            return;
        }

        $dir = $this->uploadDirectory($userId, $uploadId);
        if (File::isDirectory($dir)) {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Gabungkan seluruh potongan biner, cek ukuran total, dan validasi struktur ZIP/XLSX.
     */
    protected function assembleChunks(
        string $dir,
        string $assembledPath,
        int $totalChunks,
        int $expectedSize,
        string $ext
    ): void {
        $out = fopen($assembledPath, 'wb');
        if ($out === false) {
            throw new \RuntimeException('Gagal membuat file gabungan di server.');
        }

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $partPath = $dir.DIRECTORY_SEPARATOR."chunk_{$i}.part";
                $in = fopen($partPath, 'rb');
                if ($in === false) {
                    throw new \RuntimeException("Potongan file ke-{$i} hilang sebelum digabung.");
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }

        for ($i = 0; $i < $totalChunks; $i++) {
            @unlink($dir.DIRECTORY_SEPARATOR."chunk_{$i}.part");
        }

        clearstatcache(true, $assembledPath);
        $actualSize = File::exists($assembledPath) ? filesize($assembledPath) : false;
        if ($actualSize === false || (int) $actualSize !== $expectedSize) {
            File::deleteDirectory($dir);
            throw new \RuntimeException("Ukuran file gabungan ({$actualSize} B) tidak sesuai file asli ({$expectedSize} B).");
        }

        if (in_array($ext, ['xlsx', 'xlsm', 'zip'], true)) {
            $zip = new ZipArchive;
            if ($zip->open($assembledPath) !== true) {
                File::deleteDirectory($dir);
                throw new \RuntimeException('File '.strtoupper($ext).' terdeteksi korup setelah digabung (arsip ZIP tidak dapat dibuka). Silakan upload ulang.');
            }
            $zip->close();
        }
    }

    protected function allChunksExist(string $dir, int $totalChunks): bool
    {
        for ($i = 0; $i < $totalChunks; $i++) {
            if (! File::exists($dir.DIRECTORY_SEPARATOR."chunk_{$i}.part")) {
                return false;
            }
        }

        return true;
    }

    protected function sanitizeFilename(string $rawFilename): string
    {
        $base = basename(str_replace('\\', '/', $rawFilename));
        $clean = preg_replace('/[^\w.\- ()\']+/', '_', $base) ?: 'upload.xlsx';

        return substr($clean, 0, 180);
    }

    protected function uploadDirectory(int $userId, string $uploadId): string
    {
        return Storage::path("chunk_uploads/{$userId}/{$uploadId}");
    }

    protected function purgeStaleUploads(): void
    {
        $root = Storage::path('chunk_uploads');
        if (! File::isDirectory($root)) {
            return;
        }

        $cutoff = time() - self::STALE_TTL_SECONDS;
        foreach (File::directories($root) as $userDir) {
            foreach (File::directories($userDir) as $uploadDir) {
                if (@filemtime($uploadDir) !== false && @filemtime($uploadDir) < $cutoff) {
                    File::deleteDirectory($uploadDir);
                }
            }
        }
    }
}
