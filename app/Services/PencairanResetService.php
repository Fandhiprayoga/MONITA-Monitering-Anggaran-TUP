<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class PencairanResetService
{
    public function reset(): void
    {
        try {
            DB::transaction(function () {
                app(PencairanSubmissionSettings::class)->lock();

                $attachments = DB::table('pengajuan_attachments')
                    ->join('pengajuan_completions', 'pengajuan_completions.id', '=', 'pengajuan_attachments.completion_id')
                    ->select('pengajuan_attachments.disk', 'pengajuan_attachments.path', 'pengajuan_completions.pengajuan_id')
                    ->get();

                foreach ($attachments as $attachment) {
                    $prefix = 'pencairan/'.$attachment->pengajuan_id.'/';
                    if (!str_starts_with($attachment->path, $prefix)
                        || str_contains($attachment->path, '..')
                        || str_contains($attachment->path, '\\')
                        || !Storage::disk($attachment->disk)->delete($attachment->path)) {
                        throw new \RuntimeException('Lampiran pengajuan tidak dapat dihapus.');
                    }
                }

                foreach ([
                    'pengajuan_attachments', 'pengajuan_idempotencies', 'pengajuan_completions',
                    'pengajuan_histories', 'pengajuan_revisions', 'pengajuan_honor_details',
                    'pengajuan_beban_details', 'pengajuan_imprestfund_details', 'pengajuans',
                    'pengajuan_number_sequences',
                ] as $table) {
                    DB::table($table)->delete();
                }
            });
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'reset' => 'Reset gagal. Data database tidak dihapus, tetapi sebagian file lampiran mungkin sudah terhapus. Periksa log dan coba kembali.',
            ]);
        }
    }
}
