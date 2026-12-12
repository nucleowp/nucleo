<?php

declare(strict_types=1);

namespace Nucleo\Schema;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Registry;

/** Testo aggiornato degli schemi con le $defs generate; lo scrive bin/schema-build, lo confronta SchemaUpToDateTest. */
final class SchemaBuild
{
    /**
     * @param string $root cartella del plugin (con blocks/ e schema/)
     * @return array<string,string> percorso assoluto dello schema → testo con le $defs generate aggiornate
     */
    public static function files(string $root): array
    {
        $generator = new SchemaGenerator(Registry::fromDirectory($root . '/blocks'));
        $out = [];
        foreach (['document.schema.json' => $generator->documentDefs(), 'block.schema.json' => $generator->blockDefs()] as $name => $defs) {
            $path = $root . '/schema/' . $name;
            $out[$path] = SchemaFile::splice((string) file_get_contents($path), $defs); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file locale del plugin.
        }

        return $out;
    }
}
