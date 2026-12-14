<?php

declare(strict_types=1);

namespace Nucleo\Content\Csv;

defined('ABSPATH') || exit;

/**
 * Colonna del catalogo CSV di un tipo (CsvColumns::catalog).
 *
 * id: 'slug', 'title', 'status', 'date', 'excerpt', 'body', 'featuredImage', 'parent', 'menuOrder',
 * 'tax:<tassonomia>', 'field:<chiave>', 'id', 'url', 'modified'.
 * fieldType: per i campi del modello il loro tipo (text, number, select, repeater…); per le colonne di base
 * 'slug', 'text' (title), 'status', 'postdate' (date, modified), 'textarea' (excerpt), 'richtext' (body),
 * 'image' (featuredImage), 'parent', 'integer' (menuOrder, id), 'url' (url); per le tassonomie 'taxonomy'.
 * field: la definizione del campo nel modello (options, postTypes, fields…), solo per 'field:<chiave>'.
 * 'id' non è exportOnly: in import serve solo come chiave di confronto e non si scrive.
 */
final readonly class CsvColumn
{
    /** @param array<string,mixed>|null $field */
    public function __construct(
        public string $id,
        public string $label,
        public string $group,
        public string $fieldType,
        public bool $required = false,
        public bool $multiple = false,
        public bool $exportOnly = false,
        public ?array $field = null,
    ) {
    }

    /** @return array{id:string,label:string,group:string,fieldType:string,required:bool,multiple:bool,exportOnly:bool} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'group' => $this->group,
            'fieldType' => $this->fieldType,
            'required' => $this->required,
            'multiple' => $this->multiple,
            'exportOnly' => $this->exportOnly,
        ];
    }
}
