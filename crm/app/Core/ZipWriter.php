<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Самый простой сборщик zip-архива (раздел «После аудита», совет 5: «Собрать отчёт для поддержки»).
 *
 * Почему свой, а не ZipArchive. Расширение zip в PHP есть не везде: в среде разработки проекта (Docker) его
 * нет, и в сборке для Windows оно тоже не включено (php.ini лаунчера включает только curl, fileinfo, gd,
 * mbstring, openssl, pdo_mysql). Кнопка «Отчёт для поддержки» нужна именно у магазина, значит она не может
 * зависеть от необязательного расширения. Формат zip же держится на двух вещах — crc32 и deflate, — а они
 * в PHP есть всегда (zlib встроена).
 *
 * Что умеет: один архив из нескольких небольших текстовых файлов в памяти. Без папок, без шифрования,
 * без zip64 (отчёт — сотни килобайт). Открывается и проводником Windows, и 7-Zip, и unzip.
 */
final class ZipWriter
{
    /** @var list<array{name: string, data: string}> */
    private array $files = [];

    /** Имя внутри архива — только латиница, цифры, точка, дефис и подчёркивание (кодировка имён никого не ломает). */
    public function add(string $name, string $data): void
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,80}$/', $name) !== 1) {
            throw new \InvalidArgumentException('Bad zip entry name: ' . $name);
        }
        $this->files[] = ['name' => $name, 'data' => $data];
    }

    public function build(?int $time = null): string
    {
        $time ??= time();
        [$dosTime, $dosDate] = self::dosStamp($time);

        $local = '';
        $central = '';
        foreach ($this->files as $file) {
            $name = $file['name'];
            $raw = $file['data'];
            $crc = crc32($raw);
            // Сжатие необязательно: нет zlib — кладём как есть (method 0), архив остаётся правильным.
            $packed = function_exists('gzdeflate') ? (string) gzdeflate($raw, 6) : '';
            $deflated = $packed !== '' && strlen($packed) < strlen($raw);
            $body = $deflated ? $packed : $raw;
            $method = $deflated ? 8 : 0;

            $offset = strlen($local);
            $local .= "PK\x03\x04" . pack('vvvv', 20, 0, $method, $dosTime) . pack('v', $dosDate)
                . pack('VVV', $crc, strlen($body), strlen($raw))
                . pack('vv', strlen($name), 0) . $name . $body;
            $central .= "PK\x01\x02" . pack('vvvvv', 20, 20, 0, $method, $dosTime) . pack('v', $dosDate)
                . pack('VVV', $crc, strlen($body), strlen($raw))
                . pack('vvvvv', strlen($name), 0, 0, 0, 0)
                . pack('VV', 0, $offset) . $name;
        }

        $count = count($this->files);
        return $local . $central . "PK\x05\x06" . pack('vvvv', 0, 0, $count, $count)
            . pack('VV', strlen($central), strlen($local)) . pack('v', 0);
    }

    /** Время и дата в формате MS-DOS, как их хранит zip. */
    private static function dosStamp(int $time): array
    {
        $y = (int) date('Y', $time);
        if ($y < 1980) {
            $y = 1980;
        }
        $dosTime = ((int) date('H', $time) << 11) | ((int) date('i', $time) << 5) | ((int) date('s', $time) >> 1);
        $dosDate = (($y - 1980) << 9) | ((int) date('n', $time) << 5) | (int) date('j', $time);
        return [$dosTime, $dosDate];
    }
}
