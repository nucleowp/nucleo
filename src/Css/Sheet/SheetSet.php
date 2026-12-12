<?php

declare(strict_types=1);

namespace Nucleo\Css\Sheet;

defined('ABSPATH') || exit;

/**
 * Compila l'insieme dei file styles/<nome>.css del sito in un unico foglio. Prima controlla nomi, numero e pesi dei
 * file; poi analizza ogni file in ordine di nome con Analyzer. Un errore in un file annulla l'intero foglio.
 */
final class SheetSet
{
    /**
     * @param array<string,string> $files sorgente per nome, senza ".css"
     * @param (callable(string, bool): ?string)|null $resolve come in Analyzer
     * @return array{css:string,errors:list<array{file:string,line:int,column:int,code:string,message:string}>,classes:list<string>,media:list<string>}
     */
    public static function compile(array $files, ?callable $resolve = null): array
    {
        $errors = self::checkLimits($files);
        if ($errors !== []) {
            return self::result('', $errors, [], []);
        }

        $names = array_map('strval', array_keys($files));
        sort($names, SORT_STRING);
        $analyzer = new Analyzer($resolve);
        $chunks = [];
        $classes = [];
        $media = [];
        foreach ($names as $name) {
            $sheet = $analyzer->analyze($files[$name]);
            if (!$sheet->ok()) {
                foreach ($sheet->errors as $error) {
                    $errors[] = ['file' => 'styles/' . $name . '.css'] + $error->toArray();
                }
                continue;
            }
            $chunks[] = $sheet->css;
            $classes = array_merge($classes, $sheet->classes);
            $media = array_merge($media, $sheet->media);
        }
        if ($errors !== []) {
            return self::result('', $errors, [], []);
        }

        $classes = array_values(array_unique($classes));
        sort($classes, SORT_STRING);

        return self::result(implode("\n", $chunks), [], $classes, array_values(array_unique($media)));
    }

    /**
     * Nomi, numero e pesi prima dell'analisi.
     * @param array<string,string> $files
     * @return list<array{file:string,line:int,column:int,code:string,message:string}>
     */
    private static function checkLimits(array $files): array
    {
        $errors = [];
        foreach (array_keys($files) as $key) {
            $name = (string) $key;
            if (preg_match(Limits::NAME, $name) !== 1) {
                $errors[] = self::setError(
                    'styles/' . $name . '.css',
                    'invalid_name',
                    /* translators: %s: style file name */
                    sprintf(__('File name %s is not valid: use a-z, 0-9 and "-", up to 41 characters', 'nucleo'), $name)
                );
            }
        }
        if (count($files) > Limits::MAX_FILES) {
            $errors[] = self::setError(
                'styles',
                'too_many_files',
                /* translators: %d: maximum number of style files */
                sprintf(__('At most %d style files are allowed', 'nucleo'), Limits::MAX_FILES)
            );
        }
        $total = 0;
        foreach ($files as $key => $source) {
            $bytes = strlen($source);
            $total += $bytes;
            if ($bytes > Limits::MAX_FILE_BYTES) {
                $errors[] = self::setError(
                    'styles/' . (string) $key . '.css',
                    'too_large',
                    /* translators: %d: maximum size of one style file in bytes */
                    sprintf(__('Style file is larger than %d bytes', 'nucleo'), Limits::MAX_FILE_BYTES)
                );
            }
        }
        if ($total > Limits::MAX_TOTAL_BYTES) {
            $errors[] = self::setError(
                'styles',
                'too_large',
                /* translators: %d: maximum total size of style files in bytes */
                sprintf(__('Style files are larger than %d bytes together', 'nucleo'), Limits::MAX_TOTAL_BYTES)
            );
        }

        return $errors;
    }

    /** @return array{file:string,line:int,column:int,code:string,message:string} */
    private static function setError(string $file, string $code, string $message): array
    {
        return ['file' => $file, 'line' => 1, 'column' => 1, 'code' => $code, 'message' => $message];
    }

    /**
     * @param list<array{file:string,line:int,column:int,code:string,message:string}> $errors
     * @param list<string> $classes
     * @param list<string> $media
     * @return array{css:string,errors:list<array{file:string,line:int,column:int,code:string,message:string}>,classes:list<string>,media:list<string>}
     */
    private static function result(string $css, array $errors, array $classes, array $media): array
    {
        return ['css' => $css, 'errors' => $errors, 'classes' => $classes, 'media' => $media];
    }
}
