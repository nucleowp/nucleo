<?php

declare(strict_types=1);

namespace Nucleo\Sections;

defined('ABSPATH') || exit;

use Nucleo\Css\Sheet\Limits;
use Nucleo\Expr\Wp\Expr;
use Nucleo\Expr\Wp\ScopeContext;
use Nucleo\Schema\ValidationError;

/**
 * Espande i nodi nc/section-ref nel root della sezione referenziata, ricorsivamente.
 * $find(slug) restituisce ['id' => int, 'doc' => array] oppure null se la sezione è assente o nel cestino.
 */
final class SectionExpander
{
    public const TYPE = 'nc/section-ref';
    public const MAX_DEPTH = 4;

    /** Riferimento a un parametro color nello stile: "$param.sfondo". */
    private const PARAM_PREFIX = '$param.';

    /** Riferimento a un parametro dentro un valore di stile: "$param.colore" anche in "1px solid $param.colore". */
    private const PARAM_REF = '/\$param\.([A-Za-z0-9_]+)/';

    /** Tipi di parametro che il nc/section-ref può collegare ai dati del contenuto con bind "settings.params.<nome>". */
    private const DATA_TYPES = ['text', 'html', 'link', 'image', 'boolean'];

    /** Tipi il cui valore vuoto toglie il nodo con visible. */
    private const EMPTY_HIDES = ['text', 'html', 'link', 'image'];

    /** @var callable(string): ?array{id:int,doc:array<string,mixed>} */
    private $find;

    /** @param callable(string): ?array{id:int,doc:array<string,mixed>} $find */
    public function __construct(callable $find)
    {
        $this->find = $find;
    }

    /**
     * @param array<string,mixed> $doc
     * @param string|null $self slug della sezione che si sta modificando (per il rilevamento dei cicli)
     */
    public function expand(array $doc, ?string $self = null): Expansion
    {
        $st = ['errors' => [], 'missing' => [], 'deps' => [], 'origins' => [], 'bound' => [], 'found' => []];
        $ctx = [
            'scope' => null,
            'types' => [],
            'refId' => null,
            'topId' => null,
            'override' => null,
            'depth' => 0,
            'chain' => $self !== null ? [$self] : [],
        ];

        if (is_array($doc['root'] ?? null)) {
            if (($doc['kind'] ?? null) === 'section') {
                // Documento sezione salvato da solo: nessun valore passato, il required non è un errore qui.
                $decls = $this->declared($doc['params'] ?? [], null, $st);
                $ctx['scope'] = $this->resolveValues($decls, [], '/params', null, false, $st);
                $ctx['types'] = array_map(static fn (array $d): string => $d['type'], $decls);
            }
            $root = $this->processNode($doc['root'], '/root', $ctx, $st, true);
            if ($root !== null) {
                $doc['root'] = $root;
            }
        }

        return new Expansion(
            $doc,
            $st['errors'],
            $st['missing'],
            array_values(array_unique($st['deps'])),
            $st['origins'],
            $st['bound'],
        );
    }

    /**
     * Elabora un nodo di un documento o di una sezione: bind param, id, ref, figli.
     * Ritorna null se il nodo va tolto (visible falso). Il root non si toglie mai.
     * $forcedId è l'id già assegnato a una copia del bind "repeat".
     *
     * @param array<string,mixed> $node
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<string,mixed>|null
     */
    private function processNode(array $node, string $path, array $ctx, array &$st, bool $isRoot = false, ?string $forcedId = null): ?array
    {
        // Il vecchio campo 'ref' non si tocca fuori da una sezione riusabile.
        if (array_key_exists('ref', $node) && ($node['type'] ?? null) !== self::TYPE) {
            if ($ctx['refId'] !== null) {
                // Dentro una sezione espansa il nodo viene tolto in silenzio. Il root non si toglie mai.
                return $isRoot ? $node : null;
            }
            if ($ctx['scope'] !== null) {
                $this->err($st, $ctx['override'], $path . '/ref', __('legacy ref not supported inside a reusable section: use nc/section-ref', 'nucleo'));
            }

            return $node;
        }

        // Dentro una sezione i "param.<nome>" nelle espressioni del nodo diventano valori o collegamenti ai dati.
        if ($ctx['scope'] !== null) {
            $node = $this->substituteParams($node, $path, $ctx, $st);
        }

        $origId = $this->idOf($node, $path);
        $id = $forcedId ?? $this->expandedId($ctx, $isRoot, $origId);
        $hidden = false;
        if (is_array($node['bind'] ?? null)) {
            $rest = [];
            foreach ($node['bind'] as $key => $bind) {
                $key = (string) $key;
                if ($key === 'repeat') {
                    // Il repeat lo elabora processChild sui figli: qui arriva solo dal root, dove non è ammesso.
                    if ($isRoot) {
                        $this->err($st, $ctx['override'], $path . '/bind/' . $key, __('repeat bind not allowed on the root of a section', 'nucleo'));
                    }
                    continue;
                }
                if (is_array($bind) && ($bind['source'] ?? null) === 'param') {
                    if ($ctx['scope'] === null) {
                        // Un bind param fuori da una sezione riusabile non ha valori: errore e bind tolto.
                        $this->err($st, $ctx['override'], $path . '/bind/' . $key, __('parameter bind outside a reusable section', 'nucleo'));
                        continue;
                    }
                    if ($isRoot && $key === 'visible') {
                        // Il root di una sezione non si nasconde: errore e bind tolto.
                        $this->err($st, $ctx['override'], $path . '/bind/' . $key, __('visible bind not allowed on the root of a section', 'nucleo'));
                        continue;
                    }
                    // empty: true inverte visible (il nodo si vede quando il parametro è vuoto): solo su visible, senza trasformazioni.
                    if (
                        array_key_exists('empty', $bind) && ($key !== 'visible' || $bind['empty'] !== true
                        || array_key_exists('equals', $bind) || array_key_exists('map', $bind) || array_key_exists('format', $bind))
                    ) {
                        $this->err($st, $ctx['override'], $path . '/bind/' . $key, __('empty: true applies only to bind visible, without equals, map or format', 'nucleo'), $key, ['visible'], __('use {"source": "param", "field": "<parameter>", "empty": true} on visible', 'nucleo'));
                        continue;
                    }
                    // Parametro collegato ai dati dal nc/section-ref: il bind del nodo diventa quello dinamico.
                    $data = $this->dataBind($key, $bind, $path, $ctx, $st);
                    if ($data === false) {
                        continue;
                    }
                    if (($data['never'] ?? false) === true) {
                        // empty su un parametro con fallback non vuoto: il valore non è mai vuoto, il nodo si toglie.
                        $hidden = true;
                        continue;
                    }
                    if ($key === 'visible' && $data !== null) {
                        // visible su un parametro collegato ai dati: il nodo si nasconde quando il dato è vuoto.
                        if (isset($data['expr'])) {
                            // Condizione espressa: entra in visibility.when come expr, senza mischiare le forme.
                            $visibility = is_array($node['visibility'] ?? null) ? $node['visibility'] : [];
                            $when = $visibility['when'] ?? null;
                            if (is_array($when) && isset($when['expr']) && is_string($when['expr'])) {
                                $visibility['when'] = ['expr' => '(' . $when['expr'] . ') and (' . $data['expr'] . ')'];
                            } elseif (is_array($when) && $when !== []) {
                                $translated = Expr::service()->translate('when', $when, new ScopeContext('page'));
                                if ($translated['kind'] !== 'ok') {
                                    $this->err($st, $ctx['override'], $path . '/visibility/when', __('a visibility list cannot be combined with a parameter bound to an expression', 'nucleo'), null, [], __('write the whole visibility as expr', 'nucleo'), 'expr_mixed_form');
                                    continue;
                                }
                                $visibility['when'] = ['expr' => '(' . $translated['expr'] . ') and (' . $data['expr'] . ')'];
                            } else {
                                $visibility['when'] = ['expr' => $data['expr']];
                            }
                            $node['visibility'] = $visibility;
                            continue;
                        }
                        if ($data !== []) {
                            $visibility = is_array($node['visibility'] ?? null) ? $node['visibility'] : [];
                            $when = is_array($visibility['when'] ?? null) ? $visibility['when'] : [];
                            $when[] = $data;
                            $visibility['when'] = $when;
                            $node['visibility'] = $visibility;
                        }
                        continue;
                    }
                    if ($data !== null) {
                        $rest[$key] = $data;
                        continue;
                    }
                    $hidden = $this->applyParamBind($node, $key, $bind, $path, $ctx, $st, $id) || $hidden;
                    continue;
                }
                $rest[$key] = $bind;
            }
            if ($rest === []) {
                unset($node['bind']);
            } else {
                $node['bind'] = $rest;
            }
        }

        if (is_array($node['style'] ?? null)) {
            $node['style'] = $this->styleParams($node['style'], $path, $ctx, $st, $id);
            if ($node['style'] === []) {
                unset($node['style']);
            }
        }

        if ($hidden && !$isRoot) {
            return null;
        }

        if ($id !== null) {
            $node['id'] = $id;
            $st['origins'][$id] = $ctx['topId'];
        }

        if (($node['type'] ?? null) === self::TYPE) {
            return $this->expandRef($node, $path, $ctx, $st);
        }

        if (is_array($node['children'] ?? null)) {
            $children = [];
            foreach ($node['children'] as $i => $child) {
                if (!is_array($child)) {
                    $children[] = $child;
                    continue;
                }
                foreach ($this->processChild($child, $path . '/children/' . $i, $ctx, $st) as $res) {
                    $children[] = $res;
                }
            }
            $node['children'] = $children;
        }

        return $node;
    }

    /**
     * Elabora un figlio. Con un bind "repeat" ritorna una copia per voce della lista, nello stesso genitore e nello stesso ordine.
     * Lista vuota o assente: nessuna copia, il nodo va tolto.
     *
     * @param array<string,mixed> $child
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return list<array<string,mixed>>
     */
    private function processChild(array $child, string $path, array $ctx, array &$st): array
    {
        $bind = is_array($child['bind'] ?? null) ? $child['bind'] : [];
        if (!array_key_exists('repeat', $bind)) {
            $res = $this->processNode($child, $path, $ctx, $st);

            return $res === null ? [] : [$res];
        }

        $items = $this->repeatItems($bind['repeat'], $path, $ctx, $st);
        unset($bind['repeat']);
        if ($bind === []) {
            unset($child['bind']);
        } else {
            $child['bind'] = $bind;
        }
        if ($items === null) {
            // Bind sbagliato: l'errore è già registrato e il nodo resta una volta, senza repeat.
            $res = $this->processNode($child, $path, $ctx, $st);

            return $res === null ? [] : [$res];
        }

        $origId = $this->idOf($child, $path);
        $out = [];
        foreach ($items as $index => $voce) {
            $cloneId = $this->cloneId($origId, $index, $ctx, $st);
            // Nel clone e nei discendenti "item" vale la voce; ogni clone ha il suo refId, così gli id dei discendenti restano unici.
            $cloneCtx = $ctx;
            $cloneCtx['scope']['item'] = $voce;
            // Una voce di lista di oggetti è di tipo object: i suoi campi si leggono con "item.<campo>".
            $cloneCtx['types']['item'] = is_array($voce) ? 'object' : 'text';
            $cloneCtx['refId'] = $cloneId;
            $cloneCtx['repeated'] = true;
            $res = $this->processNode($child, $path, $cloneCtx, $st, false, $cloneId);
            if ($res !== null) {
                $out[] = $res;
            }
        }

        return $out;
    }

    /**
     * Voci del bind "repeat": lista vuota se il parametro non ha valore; null con un errore se il bind non è valido.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return list<string>|null
     */
    private function repeatItems(mixed $bind, string $path, array $ctx, array &$st): ?array
    {
        $at = $path . '/bind/repeat';
        if (!is_array($bind) || ($bind['source'] ?? null) !== 'param') {
            $this->err($st, $ctx['override'], $at, __('repeat bind needs source param', 'nucleo'));

            return null;
        }
        if ($ctx['scope'] === null) {
            $this->err($st, $ctx['override'], $at, __('parameter bind outside a reusable section', 'nucleo'));

            return null;
        }
        $field = $bind['field'] ?? null;
        if (!is_string($field) || $field === '') {
            $this->err($st, $ctx['override'], $at, __('bind field missing', 'nucleo'));

            return null;
        }
        // Accetta "param.<lista>" oltre al nome nudo, a meno che "param" non sia un parametro dichiarato.
        if (str_starts_with($field, 'param.') && !array_key_exists('param', $ctx['scope'])) {
            $field = substr($field, 6);
        }
        if (!array_key_exists($field, $ctx['scope'])) {
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('undeclared parameter: %s', 'nucleo'), $field), $field, array_keys($ctx['scope']));

            return null;
        }
        if (($ctx['types'][$field] ?? null) !== 'list') {
            $this->err($st, $ctx['override'], $at, __('repeat only on list parameters', 'nucleo'), $field, [], __('declare the parameter with type list', 'nucleo'));

            return null;
        }
        $value = $ctx['scope'][$field];

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * Id di una copia del bind "repeat": base del nodo senza caratteri non ammessi, troncata, con l'indice in coda.
     * Se l'id è già assegnato nell'espansione usa un hash, così resta unico.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     */
    private function cloneId(string $origId, int $index, array $ctx, array &$st): string
    {
        $suffix = (string) $index;
        $base = substr((string) preg_replace('/[^a-z0-9]/', '', strtolower($origId)), 0, 12 - strlen($suffix));
        $id = ($base !== '' ? $base : 'n') . $suffix;
        if (array_key_exists($id, $st['origins'])) {
            $id = substr(sha1(($ctx['refId'] ?? '') . '/' . $origId . '/' . $index), 0, 12);
        }

        return $id;
    }

    /**
     * Espande un nodo nc/section-ref. Il nodo ha già bind e id risolti nel contesto esterno.
     *
     * @param array<string,mixed> $node
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<string,mixed>
     */
    private function expandRef(array $node, string $path, array $ctx, array &$st): array
    {
        $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
        $slug = $settings['section'] ?? null;
        $at = $path . '/settings/section';
        if (!is_string($slug) || $slug === '') {
            $this->err($st, $ctx['override'], $at, __('section slug missing', 'nucleo'));
            return $node;
        }

        $nodeId = $this->idOf($node, $path);
        // Il ciclo si controlla prima della ricerca: la sezione in creazione non è ancora nel database.
        if (in_array($slug, $ctx['chain'], true)) {
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: section slug. */ __('section loop: %s', 'nucleo'), $slug));
            return $node;
        }
        // Ogni slug si risolve una sola volta per expand(), anche se citato più volte.
        if (!array_key_exists($slug, $st['found'])) {
            $st['found'][$slug] = ($this->find)($slug);
        }
        $found = $st['found'][$slug];
        if ($found === null) {
            $st['deps'][] = 'section-slug:' . $slug;
            $st['missing'][] = ['id' => $ctx['topId'] ?? $nodeId, 'section' => $slug];
            return $node;
        }
        $st['deps'][] = 'section:' . $found['id'];
        $st['deps'][] = 'section-slug:' . $slug;

        $depth = $ctx['depth'] + 1;
        if ($depth > self::MAX_DEPTH) {
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %d: maximum depth. */ __('too many nested sections (maximum %d)', 'nucleo'), self::MAX_DEPTH));
            return $node;
        }

        $root = $found['doc']['root'] ?? null;
        if (!is_array($root)) {
            $this->err($st, $ctx['override'], $at, __('section has no root', 'nucleo'));
            return $node;
        }

        // Errori e mancanze dentro una sezione annidata finiscono sul nodo ref del documento esterno.
        $override = $ctx['override'] ?? $at;
        $decls = $this->declared($found['doc']['params'] ?? [], $override, $st);
        $given = is_array($settings['params'] ?? null) ? $settings['params'] : [];
        $data = $this->dataParams($node, $decls, $path, $ctx, $st);
        // Un parametro collegato ai dati non è mai obbligatorio qui: il valore vero arriva a runtime, anche per image.
        $checkDecls = $decls;
        foreach (array_keys($data) as $name) {
            if (!isset($decls[$name])) {
                continue;
            }
            $checkDecls[$name] = ['required' => false] + $decls[$name];
            if (!array_key_exists($name, $given) && !$decls[$name]['hasDefault'] && !in_array($decls[$name]['type'], ['image', 'boolean'], true)) {
                $given[$name] = '';
            }
        }
        $values = $this->resolveValues($checkDecls, $given, $path . '/settings/params', $ctx['override'], true, $st);

        $topId = $ctx['topId'] ?? $nodeId;
        $st['origins'][$nodeId] = $topId;
        $inner = [
            'scope' => $values,
            'data' => $data,
            'types' => array_map(static fn (array $d): string => $d['type'], $decls),
            'refId' => $nodeId,
            'topId' => $topId,
            'override' => $override,
            'depth' => $depth,
            'chain' => [...$ctx['chain'], $slug],
        ];
        $expanded = $this->processNode($root, '/root', $inner, $st, true) ?? $node;

        // I figli del ref appartengono al documento esterno: si espandono con il suo contesto e prendono il posto di nc/slot.
        $slotted = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $i => $child) {
            if (is_array($child)) {
                array_push($slotted, ...$this->processChild($child, $path . '/children/' . $i, $ctx, $st));
            }
        }
        $filled = SlotFiller::fill($expanded, $slotted);
        foreach ($filled['errors'] as $message) {
            $this->err($st, $ctx['override'], $slotted === [] ? $at : $path . '/children', $message);
        }
        $expanded = $filled['root'];

        if (array_key_exists('visibility', $node)) {
            $expanded['visibility'] = $node['visibility'];
        }
        if (array_key_exists('behaviors', $node)) {
            $expanded['behaviors'] = $node['behaviors'];
        }
        // Lingua, script e classi dell'istanza vanno sulla radice della sezione. Lingua e script sostituiscono quelli
        // della sezione; le classi si aggiungono.
        $own = is_array($expanded['settings'] ?? null) ? $expanded['settings'] : [];
        $passed = [];
        if (is_string($settings['lang'] ?? null) && $settings['lang'] !== '') {
            $passed['lang'] = $settings['lang'];
        }
        if (isset($settings['script'])) {
            $passed['script'] = $settings['script'];
        }
        if (isset($settings['className'])) {
            $passed['className'] = self::mergedClasses($own['className'] ?? null, $settings['className']);
            if ($passed['className'] === null) {
                unset($passed['className']);
                $this->err(
                    $st,
                    $ctx['override'],
                    $path . '/settings/className',
                    __('the classes of the reference and those of the section root together are more than 8', 'nucleo'),
                    $settings['className'],
                    [],
                    __('remove a class from the reference or from the section root', 'nucleo'),
                );
            }
        }
        if ($passed !== []) {
            $expanded['settings'] = $passed + $own;
        }

        return $expanded;
    }

    /**
     * Classi della radice della sezione seguite da quelle del nc/section-ref, senza ripetizioni; null se insieme superano
     * il massimo. Un valore del riferimento non valido resta com'è: il validatore vede solo il documento espanso e lo segnala lì.
     */
    private static function mergedClasses(mixed $own, mixed $given): mixed
    {
        $valid = static fn (mixed $value): bool => is_string($value) && preg_match(Limits::CLASS_NAME, $value) === 1;
        if (!$valid($given) || !$valid($own)) {
            return $given;
        }
        $names = explode(' ', $given);
        if (count($names) !== count(array_unique($names))) {
            return $given;
        }
        $merged = implode(' ', array_unique([...explode(' ', $own), ...$names]));

        return $valid($merged) ? $merged : null;
    }

    /**
     * Bind "settings.params.<nome>" del nc/section-ref con una sorgente dati (post, item, acf...): nome → bind.
     * Vale per i parametri text, html, link e image; gli altri casi sono errori, non bind ignorati.
     *
     * @param array<string,mixed> $node
     * @param array<string,array{type:string,required:bool,hasDefault:bool,default:mixed,fields:?array<string,string>}> $decls
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<string,array<string,mixed>>
     */
    private function dataParams(array $node, array $decls, string $path, array $ctx, array &$st): array
    {
        $out = [];
        foreach (is_array($node['bind'] ?? null) ? $node['bind'] : [] as $key => $bind) {
            if (preg_match('/^settings\.params\.(.+)$/D', (string) $key, $m) !== 1 || !is_array($bind)) {
                continue;
            }
            $at = $path . '/bind/' . $key;
            $name = $m[1];
            if (!array_key_exists($name, $decls)) {
                $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('undeclared parameter: %s', 'nucleo'), $name), $name, array_keys($decls));
                continue;
            }
            if (!in_array($decls[$name]['type'], self::DATA_TYPES, true)) {
                $this->err($st, $ctx['override'], $at, __('only text, html, link, image and boolean parameters can be bound to data', 'nucleo'), $decls[$name]['type'], self::DATA_TYPES);
                continue;
            }
            $hasParts = is_array($bind['parts'] ?? null);
            if ($hasParts && $decls[$name]['type'] === 'boolean') {
                // Un booleano è vero o falso: non si compone da più parti di testo.
                $this->err($st, $ctx['override'], $at, __('a boolean parameter bound to data takes one source and field, not parts', 'nucleo'));
                continue;
            }
            $hasExpr = is_string($bind['expr'] ?? null) && $bind['expr'] !== '';
            if (!$hasParts && !$hasExpr && (!is_string($bind['source'] ?? null) || !is_string($bind['field'] ?? null) || $bind['field'] === '')) {
                $this->err($st, $ctx['override'], $at, __('bind field missing', 'nucleo'));
                continue;
            }
            $out[$name] = array_intersect_key($bind, ['expr' => 1, 'source' => 1, 'field' => 1, 'fallback' => 1, 'format' => 1, 'equals' => 1, 'map' => 1, 'case' => 1, 'template' => 1, 'parts' => 1, 'separator' => 1, 'via' => 1]);
        }

        return $out;
    }

    /**
     * Bind param di un nodo su un parametro collegato ai dati: il bind dinamico da tenere, null se il parametro
     * ha un valore fisso, false se l'uso non è ammesso (errore già registrato).
     * Per visible: la condizione {is: filled, source, field} da aggiungere a visibility.when, oppure [] se il
     * parametro ha un fallback non vuoto (il nodo mostra sempre qualcosa e resta visibile).
     *
     * @param array<string,mixed> $bind
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<string,mixed>|false|null
     */
    private function dataBind(string $key, array $bind, string $path, array $ctx, array &$st): array|false|null
    {
        $field = is_string($bind['field'] ?? null) ? $bind['field'] : '';
        $parts = explode('.', $field, 2);
        $data = $ctx['data'][$parts[0]] ?? null;
        if (!is_array($data)) {
            return null;
        }
        $at = $path . '/bind/' . $key;
        $sub = $parts[1] ?? null;
        $transformed = array_key_exists('format', $bind) || array_key_exists('equals', $bind) || array_key_exists('map', $bind);
        // empty: true su visible inverte la condizione (il nodo si vede quando il dato è vuoto).
        $empty = $key === 'visible' && ($bind['empty'] ?? null) === true;
        // Sotto-campo alt: testo alternativo di un'immagine (post con campo image, campo nucleo o campo del termine).
        $alt = $key !== 'visible' && $sub === 'alt' && (in_array($data['source'] ?? null, ['nucleo', 'term'], true) || (($data['source'] ?? null) === 'post' && ($data['field'] ?? null) === 'image'));
        $allowed = $key === 'visible' || preg_match('/^(content|settings)\./', $key) === 1;
        // Un booleano collegato ai dati governa solo la visibilità.
        if (($ctx['types'][$parts[0]] ?? null) === 'boolean' && $key !== 'visible') {
            $this->err($st, $ctx['override'], $at, __('a boolean parameter bound to data can only control visibility', 'nucleo'), $key, [], __('bind visible to the parameter instead', 'nucleo'));
            return false;
        }
        if (!$allowed || ($sub !== null && $sub !== 'src' && !$alt) || ($key === 'visible' && $transformed)) {
            $this->err($st, $ctx['override'], $at, __('a parameter bound to data fills only content and settings, or visible, without sub-fields other than src and alt; format, equals and map do not apply to visible', 'nucleo'), $key, [], __('visible hides the node when the data is empty', 'nucleo'));
            return false;
        }
        // Fallback: quello del nodo, poi quello del nc/section-ref, poi il valore fisso del parametro.
        $fallback = $bind['fallback'] ?? $data['fallback'] ?? $ctx['scope'][$parts[0]] ?? null;
        if (is_array($fallback)) {
            $fallback = $fallback['src'] ?? null;
        }
        if (is_string($data['expr'] ?? null)) {
            // Parametro collegato con un'espressione: il nodo prende l'espressione del dato, con il fallback se c'è.
            $hasFallback = is_string($fallback) && trim($fallback) !== '';
            if ($key === 'visible') {
                if ($hasFallback) {
                    return $empty ? ['never' => true] : [];
                }
                $isBoolean = ($ctx['types'][$parts[0]] ?? null) === 'boolean';
                if ($empty) {
                    return ['expr' => $isBoolean ? 'not (' . $data['expr'] . ')' : 'empty(' . $data['expr'] . ')'];
                }

                return ['expr' => $isBoolean ? $data['expr'] : 'filled(' . $data['expr'] . ')'];
            }
            $out = ['expr' => $data['expr']];
            if (is_string($fallback) && $fallback !== '') {
                $out['fallback'] = $fallback;
            }

            return $out;
        }
        if ($key === 'visible') {
            // Booleano: il nodo si vede quando il dato è vero (la sorgente è sempre un singolo campo, vedi dataParams).
            if (($ctx['types'][$parts[0]] ?? null) === 'boolean') {
                return ['is' => $empty ? 'not_equals' : 'equals', 'source' => $data['source'], 'field' => $data['field'], 'value' => true] + self::viaOf($data);
            }
            if (is_string($fallback) && trim($fallback) !== '') {
                return $empty ? ['never' => true] : [];
            }
            // Un parametro con parts è pieno se almeno una parte ha un valore: il testo unito non è vuoto.
            if (is_array($data['parts'] ?? null)) {
                $sources = [];
                foreach ($data['parts'] as $part) {
                    if (is_array($part) && is_string($part['source'] ?? null) && is_string($part['field'] ?? null)) {
                        $sources[] = ['source' => $part['source'], 'field' => $part['field']] + self::viaOf($part);
                    }
                }

                return ['is' => $empty ? 'empty' : 'filled', 'parts' => $sources];
            }

            return ['is' => $empty ? 'empty' : 'filled', 'source' => $data['source'], 'field' => $data['field']] + self::viaOf($data);
        }
        if (is_array($data['parts'] ?? null)) {
            // Il parametro del section-ref ha parts: passano le sue parti e il suo separator.
            $out = ['parts' => $data['parts']];
            if (is_string($data['separator'] ?? null)) {
                $out['separator'] = $data['separator'];
            }
        } else {
            $out = ['source' => $data['source'], 'field' => $alt ? ((string) $data['field']) . '.alt' : $data['field']];
            // Le chiavi di trasformazione del bind sul section-ref prima, poi quelle del parametro interno.
            foreach (['format', 'equals', 'map', 'case', 'template', 'via'] as $name) {
                if (array_key_exists($name, $data)) {
                    $out[$name] = $data[$name];
                } elseif (array_key_exists($name, $bind)) {
                    $out[$name] = $bind[$name];
                }
            }
        }
        if (is_string($fallback) && $fallback !== '') {
            $out['fallback'] = $fallback;
        }

        return $out;
    }

    /**
     * via di un bind o di una parte, se c'è: si porta nelle condizioni ricavate dal bind.
     * @param array<mixed> $spec
     * @return array<string,string>
     */
    private static function viaOf(array $spec): array
    {
        return is_string($spec['via'] ?? null) ? ['via' => $spec['via']] : [];
    }

    /**
     * Gruppo di stile della chiave "style.<prop>[.<bp>]" che il blocco del nodo non ha; null se lo ha o se non si sa.
     * @param array<mixed> $node
     */
    private static function unsupportedStyle(array $node, string $key): ?string
    {
        $prop = explode('.', $key)[1] ?? '';
        $group = \Nucleo\Css\PropertyMap::group($prop);
        $manifest = is_string($node['type'] ?? null) ? \Nucleo\Services::registry()->get($node['type']) : null;
        if ($group === null || $manifest === null) {
            return null;
        }
        $groups = is_array($manifest->supports['style'] ?? null) ? $manifest->supports['style'] : [];

        return in_array($group, $groups, true) ? null : $group;
    }

    /**
     * Applica un bind "param" a un nodo. Ritorna true se il nodo va tolto (visible falso, o visible su testo vuoto,
     * o immagine src vuota senza fallback).
     * Con $id e profondità 1 registra il parametro del nc/section-ref del documento in $st['bound'].
     *
     * @param array<mixed> $node
     * @param array<string,mixed> $bind
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     */
    private function applyParamBind(array &$node, string $key, array $bind, string $path, array $ctx, array &$st, ?string $id): bool
    {
        $at = $path . '/bind/' . $key;
        $prefix = explode('.', $key)[0];
        if ($key !== 'visible' && !in_array($prefix, ['content', 'settings', 'style'], true)) {
            $this->err($st, $ctx['override'], $at, __('bind key not supported', 'nucleo'), $key);
            return false;
        }
        // Uno stile che il blocco non ha: errore già al salvataggio della sezione, non solo sulla pagina che sceglie
        // quel valore. Solo sulla sezione stessa (nessun override): le pagine già salvate non diventano non valide.
        if ($prefix === 'style' && $ctx['override'] === null && ($unsupported = self::unsupportedStyle($node, $key)) !== null) {
            $this->err($st, $ctx['override'], $at, sprintf(
                /* translators: 1: style group, 2: block type. */
                __('style group "%1$s" not supported by %2$s: put the bind on a nc/container around it', 'nucleo'),
                $unsupported,
                (string) ($node['type'] ?? ''),
            ), $key);
            return false;
        }
        $field = $bind['field'] ?? null;
        if (!is_string($field) || $field === '') {
            $this->err($st, $ctx['override'], $at, __('bind field missing', 'nucleo'));
            return false;
        }

        $parts = explode('.', $field, 2);
        $name = $parts[0];
        $sub = $parts[1] ?? null;
        if (!array_key_exists($name, $ctx['scope'])) {
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('undeclared parameter: %s', 'nucleo'), (string) $name), $name, array_keys($ctx['scope']));
            return false;
        }
        // La voce di un repeat non è un parametro del nc/section-ref: non entra in $st['bound'].
        if ($id !== null && $ctx['depth'] === 1 && !(($ctx['repeated'] ?? false) && $name === 'item')) {
            $st['bound'][$id][$key] = $name;
        }

        // Percorso puntato ("item.photo.alt"): ogni segmento entra in un campo annidato.
        $value = $ctx['scope'][$name];
        if ($sub !== null) {
            foreach (explode('.', $sub) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }
        }
        // empty: true su visible: il nodo resta solo se il valore è vuoto (testo vuoto, immagine senza src,
        // lista senza voci, booleano falso).
        if ($key === 'visible' && ($bind['empty'] ?? null) === true) {
            if (is_array($value) && !array_is_list($value)) {
                $value = $value['src'] ?? null;
            }

            return !($value === null || $value === false || $value === [] || (is_string($value) && trim($value) === ''));
        }
        // Lista: visible toglie il nodo se la lista è vuota o assente (un elenco di fatti senza voci, un repeat a vuoto).
        $plainList = $sub === null && ($ctx['types'][$name] ?? null) === 'list'
            && !array_key_exists('equals', $bind) && !is_array($bind['map'] ?? null);
        if ($key === 'visible' && $plainList) {
            return $value === null || $value === [];
        }
        // Immagine: il bind prende la src ("photo" o un parametro immagine senza sotto-campo).
        if (is_array($value)) {
            $value = $value['src'] ?? null;
        }

        // equals: il valore diventa true o false. Un'immagine confronta la sua src, già presa sopra.
        $transformed = false;
        if (array_key_exists('equals', $bind)) {
            $value = $value === $bind['equals'];
            $transformed = true;
        }
        // map: la chiave è "true"/"false" per un booleano, la stringa stessa per una stringa; altrimenti non c'è chiave.
        if (is_array($bind['map'] ?? null)) {
            $mapKey = is_bool($value) ? ($value ? 'true' : 'false') : (is_string($value) ? $value : null);
            $value = $mapKey === null ? null : ($bind['map'][$mapKey] ?? null);
            $transformed = true;
        }

        if ($key === 'visible') {
            if ($transformed) {
                return $value === false || $value === null;
            }
            if ($value === false) {
                return true;
            }
            // Testo, html, link e immagine, e ogni campo di un oggetto (item.x): il nodo si toglie se il valore è vuoto o assente.
            $type = $ctx['types'][$name] ?? null;

            return ($sub !== null || in_array($type, self::EMPTY_HIDES, true))
                && ($value === null || (is_string($value) && trim($value) === ''));
        }

        $blankSrc = $key === 'content.src' && is_string($value) && trim($value) === '';
        if ($value === null || $blankSrc) {
            $fallback = $bind['fallback'] ?? null;
            // Per la src di un'immagine un fallback vuoto non conta.
            if ($key === 'content.src' && is_string($fallback) && trim($fallback) === '') {
                $fallback = null;
            }
            if (is_string($fallback)) {
                $value = $fallback;
            } elseif ($key === 'content.src' && (!is_array($node['content'] ?? null) || !is_string($node['content']['src'] ?? null) || trim($node['content']['src']) === '')) {
                // Src vuota senza fallback e nel nodo: l'immagine si toglie, senza errore.
                return true;
            } elseif ($value === null) {
                // Senza valore né fallback resta il valore scritto nel nodo: fa da segnaposto.
                return false;
            }
        }
        self::setAt($node, $key, $value);

        return false;
    }

    /**
     * Sostituisce "param.<nome>" nelle espressioni del nodo: bind, visibility.when, settings.where e settings.orderBy.
     *
     * @param array<string,mixed> $node
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<string,mixed>
     */
    private function substituteParams(array $node, string $path, array $ctx, array &$st): array
    {
        if (is_array($node['bind'] ?? null)) {
            $node['bind'] = $this->exprWalk($node['bind'], $path . '/bind', $ctx, $st);
        }
        if (is_array($node['visibility'] ?? null) && is_array($node['visibility']['when'] ?? null)) {
            $node['visibility']['when'] = $this->exprWalk($node['visibility']['when'], $path . '/visibility/when', $ctx, $st);
        }
        if (is_array($node['settings'] ?? null)) {
            foreach (['where', 'orderBy'] as $field) {
                if (is_array($node['settings'][$field] ?? null)) {
                    $node['settings'][$field] = $this->exprWalk($node['settings'][$field], $path . '/settings/' . $field, $ctx, $st);
                }
            }
        }

        return $node;
    }

    /**
     * Ogni stringa sotto la chiave "expr", a qualunque profondità di $value, passa da exprText.
     *
     * @param array<mixed> $value
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<mixed>
     */
    private function exprWalk(array $value, string $at, array $ctx, array &$st): array
    {
        foreach ($value as $key => $item) {
            if ($key === 'expr' && is_string($item)) {
                $value[$key] = $this->exprText($item, $at, $ctx, $st);
            } elseif (is_array($item)) {
                $value[$key] = $this->exprWalk($item, $at . '/' . $key, $ctx, $st);
            }
        }

        return $value;
    }

    /**
     * Sostituisce ogni "param.<nome>" di una espressione con il valore del parametro, o con il suo collegamento ai dati.
     * Un nome non dichiarato resta com'è: l'errore lo dà la validazione dell'espressione.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     */
    private function exprText(string $expr, string $at, array $ctx, array &$st): string
    {
        $byName = [];
        foreach (ParamExpr::names($expr) as $name) {
            if (is_array($ctx['data'][$name] ?? null)) {
                $text = $this->dataExpr($name, $ctx['data'][$name], $at, $ctx, $st);
                if ($text !== null) {
                    $byName[$name] = $text;
                }
                continue;
            }
            if (!array_key_exists($name, $ctx['scope'])) {
                continue;
            }
            $value = $ctx['scope'][$name];
            if ($value === null) {
                $byName[$name] = 'null';
                continue;
            }
            $literal = ParamExpr::literal($value);
            if ($literal === null) {
                $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('parameter value not usable in an expression: %s', 'nucleo'), $name), $name, [], __('use a text, number, boolean, list or map value', 'nucleo'), 'expr_param_value');
                continue;
            }
            $byName[$name] = $literal;
        }

        return ParamExpr::substitute($expr, $byName);
    }

    /**
     * Testo che sostituisce "param.<nome>" per un parametro collegato ai dati: la sua espressione, con il fallback se c'è.
     * Un bind scritto in forma vecchia si traduce con il servizio delle espressioni. Null se non si può scrivere (errore registrato).
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     */
    private function dataExpr(string $name, array $data, string $at, array $ctx, array &$st): ?string
    {
        if (!is_string($data['expr'] ?? null)) {
            $result = Expr::service()->translate('bind', $data, new ScopeContext('page'));
            if (($result['kind'] ?? null) === 'ok' && is_string($result['expr'] ?? null)) {
                return $result['expr'];
            }
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('parameter %s cannot be used in an expression', 'nucleo'), $name), $name, [], __('bind the parameter with {expr}', 'nucleo'), 'expr_param_legacy');

            return null;
        }
        $fallback = $data['fallback'] ?? null;
        if ($fallback === null || $fallback === '') {
            return $data['expr'];
        }
        $literal = ParamExpr::literal($fallback);
        if ($literal === null) {
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('fallback of parameter %s not usable in an expression', 'nucleo'), $name), $name, [], __('use a text, number or boolean fallback', 'nucleo'), 'expr_param_value');

            return null;
        }

        return '(' . $data['expr'] . ') ?? ' . $literal;
    }

    /**
     * Sostituisce ogni "$param.<nome>" nei valori di style (anche per breakpoint) con il valore di un parametro color,
     * anche dentro una stringa come "1px solid $param.colore". Il valore è un token $color.* (ParamTypes::matches);
     * il risultato passa poi dalla validazione dello stile come ogni altro valore.
     * Se un riferimento non si risolve (né valore né default) la proprietà resta fuori.
     *
     * @param array<mixed> $style
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     * @return array<mixed>
     */
    private function styleParams(array $style, string $path, array $ctx, array &$st, ?string $id): array
    {
        foreach ($style as $prop => $value) {
            $responsive = is_array($value);
            $entries = $responsive ? $value : ['' => $value];
            foreach ($entries as $bp => $one) {
                if (!is_string($one) || !str_contains($one, self::PARAM_PREFIX)) {
                    continue;
                }
                $at = $path . '/style/' . $prop . ($responsive ? '/' . $bp : '');
                $failed = false;
                $resolved = preg_replace_callback(
                    self::PARAM_REF,
                    function (array $m) use ($at, $ctx, $id, $prop, &$st, &$failed): string {
                        $value = $this->styleParam($m[1], $at, $ctx, $st);
                        if ($value === null) {
                            $failed = true;

                            return $m[0];
                        }
                        if ($id !== null && $ctx['depth'] === 1) {
                            // Con più riferimenti nello stesso valore resta il primo.
                            $st['bound'][$id]['style.' . $prop] ??= $m[1];
                        }

                        return $value;
                    },
                    $one,
                );
                if ($failed || $resolved === null) {
                    unset($entries[$bp]);
                    continue;
                }
                $entries[$bp] = $resolved;
            }
            if ($entries === []) {
                unset($style[$prop]);
            } else {
                $style[$prop] = $responsive ? $entries : $entries[''];
            }
        }

        return $style;
    }

    /**
     * Valore di "$param.<nome>" nello stile; null con un errore se il riferimento non è valido, null senza errore se il parametro non ha valore.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $st
     */
    private function styleParam(string $name, string $at, array $ctx, array &$st): ?string
    {
        if ($ctx['scope'] === null) {
            $this->err($st, $ctx['override'], $at, __('parameter reference outside a reusable section', 'nucleo'), self::PARAM_PREFIX . $name);
            return null;
        }
        if (!array_key_exists($name, $ctx['scope'])) {
            $this->err($st, $ctx['override'], $at, sprintf(/* translators: %s: parameter name. */ __('undeclared parameter: %s', 'nucleo'), $name), $name, array_keys($ctx['scope']));
            return null;
        }
        if (($ctx['types'][$name] ?? null) !== 'color') {
            // "/.../style/columns/lg" → "style.columns.lg": la chiave di bind che fa la stessa cosa.
            $key = 'style.' . str_replace('/', '.', substr($at, strrpos($at, '/style/') + 7));
            $fix = sprintf(
                /* translators: 1: bind key, for example style.columns.lg; 2: parameter name. */
                __('remove the reference and add to the node "bind": {"%1$s": {"source": "param", "field": "%2$s"}}; a color parameter can stay as $param', 'nucleo'),
                $key,
                $name,
            );
            $this->err($st, $ctx['override'], $at, __('only color parameters can be used in style', 'nucleo'), $name, [], $fix);
            return null;
        }
        $value = $ctx['scope'][$name];

        return is_string($value) ? $value : null;
    }

    /**
     * Dichiarazioni di doc.params. Quelle non valide diventano errori e restano fuori.
     *
     * @param array<string,mixed> $st
     * @return array<string,array{type:string,required:bool,hasDefault:bool,default:mixed,fields:?array<string,string>}>
     */
    private function declared(mixed $params, ?string $override, array &$st): array
    {
        $out = [];
        if (!is_array($params)) {
            return $out;
        }
        foreach ($params as $name => $decl) {
            $own = '/params/' . $name;
            if (!is_string($name) || !ParamTypes::validName($name)) {
                $this->err($st, $override, $own, __('invalid parameter name', 'nucleo'), $name, [], __('use lowercase letters, digits and _: ^[a-z][a-z0-9_]{0,31}$', 'nucleo'));
                continue;
            }
            $type = is_array($decl) ? ($decl['type'] ?? null) : null;
            if (!ParamTypes::known($type)) {
                $this->err($st, $override, $own, __('unknown parameter type', 'nucleo'), $type, ParamTypes::TYPES);
                continue;
            }
            $fields = is_array($decl) ? ($decl['fields'] ?? null) : null;
            if ($fields !== null && ($type !== 'list' || !ParamTypes::validFields($fields))) {
                $this->err($st, $override, $own, __('invalid parameter fields', 'nucleo'), $fields, ParamTypes::FIELD_TYPES, __('fields only on list parameters: name => type, with types text, html, link, color, boolean or image', 'nucleo'));
                continue;
            }
            $default = is_array($decl) ? ($decl['default'] ?? null) : null;
            $hasDefault = $default !== null;
            if ($hasDefault && !ParamTypes::matches($type, $default, $fields)) {
                $this->err($st, $override, $own, sprintf(/* translators: %s: parameter type. */ __('wrong default type for %s', 'nucleo'), $type), $default, [], sprintf(/* translators: %s: parameter type. */ __('the default must be of type %s', 'nucleo'), $type));
                $hasDefault = false;
            }
            $out[$name] = [
                'type' => $type,
                'required' => is_array($decl) && ($decl['required'] ?? false) === true,
                'hasDefault' => $hasDefault,
                'default' => $hasDefault ? $default : null,
                'fields' => $fields,
            ];
        }

        return $out;
    }

    /**
     * Valori di una sezione: quelli passati (null = non passato), poi i default. Ogni dichiarazione è presente, null se assente.
     *
     * @param array<string,array{type:string,required:bool,hasDefault:bool,default:mixed,fields:?array<string,string>}> $decls
     * @param array<mixed> $given
     * @param array<string,mixed> $st
     * @return array<string,mixed>
     */
    private function resolveValues(array $decls, array $given, string $paramsPath, ?string $override, bool $checkRequired, array &$st): array
    {
        $values = [];
        foreach ($given as $name => $value) {
            $own = $paramsPath . '/' . $name;
            if (!is_string($name) || !array_key_exists($name, $decls)) {
                $this->err($st, $override, $own, sprintf(/* translators: %s: parameter name. */ __('undeclared parameter: %s', 'nucleo'), (string) $name), $name, array_keys($decls));
                continue;
            }
            if ($value === null) {
                continue;
            }
            if (!ParamTypes::matches($decls[$name]['type'], $value, $decls[$name]['fields'])) {
                $this->err($st, $override, $own, sprintf(/* translators: %s: parameter type. */ __('wrong value type: expected %s', 'nucleo'), $decls[$name]['type']), $value, [], sprintf(/* translators: %s: parameter type. */ __('use a value of type %s', 'nucleo'), $decls[$name]['type']));
                continue;
            }
            $values[$name] = $value;
        }
        foreach ($decls as $name => $decl) {
            if (array_key_exists($name, $values)) {
                continue;
            }
            if ($decl['hasDefault']) {
                $values[$name] = $decl['default'];
                continue;
            }
            if ($checkRequired && $decl['required']) {
                $this->err($st, $override, $paramsPath . '/' . $name, __('required parameter without value or default', 'nucleo'));
            }
            $values[$name] = null;
        }

        return $values;
    }

    /**
     * @param array<string,mixed> $st
     * @param list<mixed> $allowed
     */
    private function err(array &$st, ?string $override, string $own, string $message, mixed $got = null, array $allowed = [], ?string $fix = null, ?string $code = null): void
    {
        $st['errors'][] = new ValidationError($override ?? $own, $message, $got, $allowed, $fix, $code);
    }

    /** @param array<string,mixed> $node */
    private function idOf(array $node, string $path): string
    {
        $id = $node['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : $path;
    }

    /**
     * Id del nodo nel documento espanso: null fuori da una sezione espansa.
     *
     * @param array<string,mixed> $ctx
     */
    private function expandedId(array $ctx, bool $isRoot, string $origId): ?string
    {
        if ($ctx['refId'] === null) {
            return null;
        }
        if ($isRoot) {
            return $ctx['refId'];
        }

        return substr($ctx['refId'], 0, 4) . substr(sha1($ctx['refId'] . '/' . $origId), 0, 8);
    }

    /**
     * Scrive il valore sul percorso puntato da key (es. "settings.params.K"), creando i livelli mancanti.
     * @param array<mixed> $node
     */
    private static function setAt(array &$node, string $key, mixed $value): void
    {
        $parts = explode('.', $key);
        $last = array_pop($parts);
        $ref = &$node;
        foreach ($parts as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref[$last] = $value;
    }
}
