<?php

namespace App\Services;

final class AdminFeedback
{
    public static function failure(string $action, \Throwable $error, string $plainMessage): string
    {
        $reference = strtoupper(bin2hex(random_bytes(3)));
        log_message('error', 'Admin action failed [{reference}] {action}: {type}: {message}', [
            'reference' => $reference,
            'action' => $action,
            'type' => get_class($error),
            'message' => $error->getMessage(),
        ]);

        return rtrim($plainMessage) . ' Jika masalah berulang, sampaikan Kode Bantuan ' . $reference . ' kepada tim teknis.';
    }

    public static function firstMissingField(array $errors, array $labels): ?string
    {
        foreach ($errors as $field => $error) {
            $label = $labels[$field] ?? 'Bagian ' . str_replace(['-', '_'], ' ', (string) $field);
            return 'Kolom ' . $label . ' belum diisi dengan benar. Periksa kolom tersebut lalu simpan kembali.';
        }

        return null;
    }
}
