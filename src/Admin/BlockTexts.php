<?php

declare(strict_types=1);

namespace Nucleo\Admin;

defined('ABSPATH') || exit;

/**
 * Titoli e descrizioni dei blocchi del plugin nella lingua dell'utente.
 * File generato da bin/block-texts dai block.nucleo.json: non modificarlo a mano.
 */
final class BlockTexts
{
    /** @return array{title:string,description:string}|null null per un blocco che non è del plugin */
    public static function get(string $name): ?array
    {
        return match ($name) {
            'nc/accordion-item' => [
                'title' => __('Accordion item', 'nucleo'),
                'description' => __('Expandable section of nc/accordion: the title is the summary, the children are the panel.', 'nucleo'),
            ],
            'nc/accordion' => [
                'title' => __('Accordion', 'nucleo'),
                'description' => __('List of expandable sections based on details and summary.', 'nucleo'),
            ],
            'nc/archive-description' => [
                'title' => __('Archive description', 'nucleo'),
                'description' => __('Description of a category, tag or archive. Empty if the archive has no description. Dynamic: read on every request.', 'nucleo'),
            ],
            'nc/archive-title' => [
                'title' => __('Archive title', 'nucleo'),
                'description' => __('Title of a category, tag or archive, without prefix. With search it shows the query. Dynamic: read on every request.', 'nucleo'),
            ],
            'nc/breadcrumbs' => [
                'title' => __('Breadcrumbs', 'nucleo'),
                'description' => __('Navigation path: Home, optional parent or post type archive, taxonomy term, post ancestors, current page. Uses Yoast or Rank Math if active, otherwise an internal generator. Dynamic.', 'nucleo'),
            ],
            'nc/button' => [
                'title' => __('Button', 'nucleo'),
                'description' => __('Link styled as a button, or an action button.', 'nucleo'),
            ],
            'nc/calendar' => [
                'title' => __('Add to calendar', 'nucleo'),
                'description' => __('Links that add an event to Google Calendar, Outlook or an .ics file.', 'nucleo'),
            ],
            'nc/collection-active' => [
                'title' => __('Collection active filters', 'nucleo'),
                'description' => __('Chips of the chosen values of a nc/collection; a click on a chip removes that value. Inside nc/collection it may sit in any container; outside it needs settings.target.', 'nucleo'),
            ],
            'nc/collection-apply' => [
                'title' => __('Collection apply', 'nucleo'),
                'description' => __('Apply button of a nc/collection, which submits the chosen filters. Inside nc/collection it may sit in any container; outside it needs settings.target.', 'nucleo'),
            ],
            'nc/collection-card' => [
                'title' => __('Collection card', 'nucleo'),
                'description' => __('Card of a nc/collection: its one child is repeated for each post. Only inside nc/collection.', 'nucleo'),
            ],
            'nc/collection-count' => [
                'title' => __('Collection count', 'nucleo'),
                'description' => __('Number of results of a nc/collection. Inside nc/collection it may sit in any container; outside it needs settings.target. The text takes {count}, {search} and {remaining}.', 'nucleo'),
            ],
            'nc/collection-empty' => [
                'title' => __('Collection empty state', 'nucleo'),
                'description' => __('Content shown when no post matches: child of nc/collection (without children it prints nothing) or of nc/query (rendered as <div class="nc-query__empty">; to frame it, put a styled nc/container inside). Only inside nc/collection or nc/query.', 'nucleo'),
            ],
            'nc/collection-filter' => [
                'title' => __('Collection filter', 'nucleo'),
                'description' => __('One filter of a nc/collection, chosen by settings.key: its label and its options (pills, checkboxes, select, dropdown, text or range). Inside nc/collection it may sit in any container; outside it needs settings.target.', 'nucleo'),
            ],
            'nc/collection-header' => [
                'title' => __('Collection header', 'nucleo'),
                'description' => __('Header of the collection, shown between the filters and the results: child of nc/collection, at most one. Rendered once, not refreshed when the visitor filters. Only inside nc/collection.', 'nucleo'),
            ],
            'nc/collection-reset' => [
                'title' => __('Collection reset', 'nucleo'),
                'description' => __('Link that clears the filters of a nc/collection. Inside nc/collection it may sit in any container; outside it needs settings.target.', 'nucleo'),
            ],
            'nc/collection-sort' => [
                'title' => __('Collection sort', 'nucleo'),
                'description' => __('Sort menu of a nc/collection, with the sorts of its settings.sorts. Inside nc/collection it may sit in any container; outside it needs settings.target.', 'nucleo'),
            ],
            'nc/collection-views' => [
                'title' => __('Collection views', 'nucleo'),
                'description' => __('Switch between grid and rows of a nc/collection (its settings.views). Inside nc/collection it may sit in any container; outside it needs settings.target.', 'nucleo'),
            ],
            'nc/collection' => [
                'title' => __('Collection', 'nucleo'),
                'description' => __('Filterable and sortable list of posts with a card, pagination or load-more, counts and a browser script. Filters and results update without reloading the page.', 'nucleo'),
            ],
            'nc/container' => [
                'title' => __('Container', 'nucleo'),
                'description' => __('Flex or grid container for columns and groups of blocks.', 'nucleo'),
            ],
            'nc/divider' => [
                'title' => __('Divider', 'nucleo'),
                'description' => __('Horizontal line separating two blocks.', 'nucleo'),
            ],
            'nc/element' => [
                'title' => __('Element', 'nucleo'),
                'description' => __('Generic element: you choose the HTML tag and safe attributes from closed lists.', 'nucleo'),
            ],
            'nc/embed' => [
                'title' => __('Embed', 'nucleo'),
                'description' => __('YouTube, Vimeo, Google Maps or another oEmbed provider known to WordPress, with a static facade; the iframe loads only on click.', 'nucleo'),
            ],
            'nc/form-actions' => [
                'title' => __('Form actions', 'nucleo'),
                'description' => __('Buttons of nc/native-form (Back, Next, Submit), with the captcha before them when the form has one. Inside nc/native-form at any depth, outside nc/form-step. Without it the buttons follow the fields.', 'nucleo'),
            ],
            'nc/form-field' => [
                'title' => __('Form field', 'nucleo'),
                'description' => __('One field of nc/native-form, printed where the block stands. The field is declared in settings.fields of the form; this block names it. Inside nc/native-form at any depth, also in containers, for example two fields side by side in a grid.', 'nucleo'),
            ],
            'nc/form-part' => [
                'title' => __('Form part', 'nucleo'),
                'description' => __('Content of a native form shown before the fields (place start) or after the buttons (place end), for example a title, an introduction or a link. Hidden after a successful submit, when nc/form-success or the outcome message take its place. Only inside nc/native-form.', 'nucleo'),
            ],
            'nc/form-step' => [
                'title' => __('Form step', 'nucleo'),
                'description' => __('One step of a multi-step nc/native-form: the fieldset with the title and the text of settings.steps[step], and the children in it. Inside nc/native-form at any depth.', 'nucleo'),
            ],
            'nc/form-success' => [
                'title' => __('Form success', 'nucleo'),
                'description' => __('Content shown instead of the outcome message after a successful submit without redirect. Hidden until then, focused when shown. Only inside nc/native-form.', 'nucleo'),
            ],
            'nc/form' => [
                'title' => __('Form', 'nucleo'),
                'description' => __('Form from an external plugin (Contact Form 7, Gravity Forms, WPForms, Fluent Forms) inserted via shortcode.', 'nucleo'),
            ],
            'nc/heading' => [
                'title' => __('Heading', 'nucleo'),
                'description' => __('Section heading from h1 to h6.', 'nucleo'),
            ],
            'nc/icon' => [
                'title' => __('Icon', 'nucleo'),
                'description' => __('Inline SVG icon: a site icon, or one of the built-in icons. A site icon with the name of a built-in icon replaces it.', 'nucleo'),
            ],
            'nc/image' => [
                'title' => __('Image', 'nucleo'),
                'description' => __('Image with srcset and sizes, LCP priority or deferred loading.', 'nucleo'),
            ],
            'nc/list' => [
                'title' => __('List', 'nucleo'),
                'description' => __('Bulleted list, optionally with an icon per item.', 'nucleo'),
            ],
            'nc/logo' => [
                'title' => __('Logo', 'nucleo'),
                'description' => __('Site logo with explicit dimensions, or the site name. Linked to the home page.', 'nucleo'),
            ],
            'nc/mega-panel' => [
                'title' => __('Mega panel', 'nucleo'),
                'description' => __('Full-width panel linked to an nc/menu item. Shown on mouse hover or focus from 768px.', 'nucleo'),
            ],
            'nc/menu-extra' => [
                'title' => __('Menu extra', 'nucleo'),
                'description' => __('Content shown inside the mobile panel of nc/menu, below its links.', 'nucleo'),
            ],
            'nc/menu' => [
                'title' => __('Menu', 'nucleo'),
                'description' => __('WordPress menu with nested or dropdown submenus. Updates when the menu changes.', 'nucleo'),
            ],
            'nc/native-form' => [
                'title' => __('Native form', 'nucleo'),
                'description' => __('Native form with fields, steps and actions: email code check, save, email, webhook, create post, user login, registration, profile and password recovery.', 'nucleo'),
            ],
            'nc/offcanvas' => [
                'title' => __('Off-canvas', 'nucleo'),
                'description' => __('Trigger button that opens a side panel holding child blocks. The panel is a modal dialog.', 'nucleo'),
            ],
            'nc/pagination' => [
                'title' => __('Pagination', 'nucleo'),
                'description' => __('Links to the pages of the main query. Outputs nothing with a single page. Dynamic.', 'nucleo'),
            ],
            'nc/post-content' => [
                'title' => __('Post content', 'nucleo'),
                'description' => __('Content of the current post or page. Dynamic: read on every request.', 'nucleo'),
            ],
            'nc/post-image' => [
                'title' => __('Featured image', 'nucleo'),
                'description' => __('Featured image of the current post. Dynamic: read on every request.', 'nucleo'),
            ],
            'nc/post-meta' => [
                'title' => __('Post meta', 'nucleo'),
                'description' => __('Date, author, categories and custom taxonomy terms of the current post. Dynamic: read on every request.', 'nucleo'),
            ],
            'nc/post-title' => [
                'title' => __('Post title', 'nucleo'),
                'description' => __('Title of the current post or page, from h1 to p. Dynamic: read on every request.', 'nucleo'),
            ],
            'nc/query' => [
                'title' => __('Post list', 'nucleo'),
                'description' => __('Post list. Without children: card with image, linked title and excerpt. With one child: the child is the card, repeated for each post. Static: updates when posts change. With relatedTo (a taxonomy slug): lists the other posts of the same type that share a term of that taxonomy with the current post, computed at request time and cached per post. With relatedTo "field:<key>" (a relation field of the post): lists the posts chosen in that field, in saved order. With where ([{field, op, value}], AND): filters on the fields of the content model; value "today" is the site date.', 'nucleo'),
            ],
            'nc/repeater' => [
                'title' => __('Repeater', 'nucleo'),
                'description' => __('Repeats its one child, the row, for each row of a repeater field of the current post. Without rows it shows the empty text, if set.', 'nucleo'),
            ],
            'nc/search' => [
                'title' => __('Search form', 'nucleo'),
                'description' => __('Site search form. Shows the current query in the results. Dynamic.', 'nucleo'),
            ],
            'nc/section-ref' => [
                'title' => __('Reusable section', 'nucleo'),
                'description' => __('Inserts a reusable section (nucleo_section) with its own parameter values.', 'nucleo'),
            ],
            'nc/section' => [
                'title' => __('Section', 'nucleo'),
                'description' => __('Full-width band with an inner container.', 'nucleo'),
            ],
            'nc/slider' => [
                'title' => __('Carousel', 'nucleo'),
                'description' => __('Series of slides: scroll-snap by slide (effect slide) or one slide at a time with a cross-fade (effect fade). Optional arrows, dots, autoplay with a pause button, loop and speed.', 'nucleo'),
            ],
            'nc/slot' => [
                'title' => __('Slot', 'nucleo'),
                'description' => __('Place in a section where the children of the nc/section-ref that uses it are inserted.', 'nucleo'),
            ],
            'nc/spacer' => [
                'title' => __('Spacing', 'nucleo'),
                'description' => __('Empty vertical space between two blocks.', 'nucleo'),
            ],
            'nc/tab-item' => [
                'title' => __('Tab item', 'nucleo'),
                'description' => __('Panel of nc/tabs: the title is the tab button, the children are the panel.', 'nucleo'),
            ],
            'nc/tabs' => [
                'title' => __('Tabs', 'nucleo'),
                'description' => __('Tabs with a title and content. Without JavaScript all contents stay visible; with JavaScript only one is shown at a time.', 'nucleo'),
            ],
            'nc/text' => [
                'title' => __('Text', 'nucleo'),
                'description' => __('Paragraph with limited rich text: bold, italic, links, line breaks, lists.', 'nucleo'),
            ],
            'nc/toc' => [
                'title' => __('Table of contents', 'nucleo'),
                'description' => __('In-page table of contents: links to the sections of the page, with the current section highlighted while scrolling.', 'nucleo'),
            ],
            'nc/video' => [
                'title' => __('Video', 'nucleo'),
                'description' => __('YouTube or Vimeo video with a static thumbnail; the iframe loads only on click.', 'nucleo'),
            ],
            default => null,
        };
    }
}
