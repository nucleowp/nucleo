<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

/**
 * Pezzi del modulo per composizione (ADR-017): nc/form-field, nc/form-step, nc/form-actions dentro nc/native-form,
 * a qualunque profondità. Al salvataggio ogni pezzo diventa un marcatore nel modello del modulo (dato `layout`
 * dello slot); a ogni richiesta FormView sostituisce i marcatori con campi, passi e pulsanti.
 * Formato: "|" separa l'argomento dalle classi del nodo (vuote se il nodo non ha stile né className).
 */
final class FormPieces
{
    public const FIELD = 'nc/form-field';
    public const STEP = 'nc/form-step';
    public const ACTIONS = 'nc/form-actions';
    public const TYPES = [self::FIELD, self::STEP, self::ACTIONS];

    /** sprintf: nome del campo, classi. */
    public const FIELD_MARK = '<!--nc:ff %s|%s-->';
    /** sprintf: indice del passo, classi. Il contenuto del passo sta tra STEP_OPEN e STEP_CLOSE. */
    public const STEP_OPEN = '<!--nc:fs %d|%s-->';
    public const STEP_CLOSE = '<!--/nc:fs-->';
    /** sprintf: classi. */
    public const ACTIONS_MARK = '<!--nc:fa |%s-->';
    /**
     * Un marcatore qualsiasi. Gruppi: 1 tipo (ff, fs, fa; vuoto per la chiusura del passo), 2 argomento, 3 classi.
     * La chiusura del passo è l'alternativa senza gruppi.
     */
    public const MARK_RE = '/<!--nc:(ff|fs|fa) ([a-z0-9_]*)\|([a-zA-Z0-9_ -]*)-->|<!--\/nc:fs-->/';
}
