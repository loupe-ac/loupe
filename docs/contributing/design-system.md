---
title: Design system
description: The tokens, the styleguide and the rules for the markup of the Loupe app.
---

The design system is the set of values and building blocks that give every page of the app one look. The tokens are values. The components are building blocks made of those values.

## The styleguide

Run the app in dev and open `/styleguide`. The page draws every token group and every catalog entry from the real stylesheet. A component appears there when its child card adds it.

The route exists in dev only. In production it does not exist.

## The tokens

All tokens live in `assets/styles/tokens.css`. `assets/styles/app.css` imports it. A token is a CSS custom property, and the comment above it is its use. A `@group` comment starts a group.

| Group | What it holds |
|---|---|
| colour | The raw colour values, and the Tailwind names for them |
| type | The font stacks. The Tailwind text sizes carry the scale |
| spacing | One step of the spacing scale, which every gap and size is a multiple of, and the px touch target |
| radius | The corner radii |
| shadow | The shadows of surfaces that float above the page |
| motion | The durations and the easing curves |

A new token appears on the styleguide with no other change.

## The stylesheets

1. `tokens.css` holds the tokens and nothing else.
2. `components/<name>.css` holds the styles of one building block. A child card adds each file with its component. `components/shell.css` holds the app shell, which has no Twig component.
3. `app.css` imports both, and holds the rules of the features.

The widget and the email stylesheet cannot import `tokens.css`. They hold copies of the values they need, and a test keeps each copy equal to the token.
In `email.css`, each copied value names its token in a trailing comment, such as `/* --accent */`, and `EmailTokensMatchAppTest` compares the two.

## The components

A building block is a Twig component under `templates/components/Ds/`. Its CSS lives in `assets/styles/components/<name>.css`, and its entry in `src/Module/DesignSystem/Catalog.php` lists its root class, variants and states.

| Component | Use | Variants |
|---|---|---|
| Button | Any action or link that looks like a button | primary, inverse, outline, success, danger, ghost, danger-ghost, icon, compact, open, on-card. Sizes sm and lg |
| Input | A one-line text field | mono |
| Select | A native select | none |
| Textarea | A multi-line text field | none |
| Label | The text that names a field. It can be a label, legend, p, span or div | none |
| FormField | One field of a form: its label, widget, hint and errors, or a wrapper for your own body | none |
| FieldErrors | The list of errors of one field | none |
| Hint | A line of help under a field | none |
| Flash | A message after an action, with a dismiss button. A `title` or an `actions` block makes the block form, for a notice with a heading and buttons | success, error, warning, info |
| EmptyState | A panel that says a list or page has nothing yet | compact, on-card. Takes an icon, a title, a body and one link |
| Badge | The status of a document in a list | in-review, draft, approved, changes-requested |
| Tag | A short label, such as a card type or a column | neutral, lime, purple, green, amber, red, teal, sky, blue, indigo, pink, orange. `raised` is for a darker surface |
| StatusChip | A state with a coloured dot and an optional reason tooltip | pending, addressed, resolved, ok, failed, neutral |
| StateMark | An icon that names what a card needs now, with its reason in an interactive tooltip | stuck, needs-you, working, waiting |
| StatusBox | The state of a card with its reason, its facts, what clears it, and the other states that apply | stuck, needs-you, working, waiting |
| Dialog | A modal that the `modal` Stimulus controller opens | document, search, full |
| Sheet | A panel that slides up from the bottom of the screen at every width, with a grab handle, a title, a back button and a close button. From the `lg` width it is a centred panel. The `sheet` controller opens it | none |
| Tabs | A strip of links or tab buttons with an underline, or a pill group that switches a view or a setting. A strip that overflows draws arrows, set by the `arrows` prop | segmented |
| Pagination | The previous, next and page-number control of a list | none |
| FilterBar | The search, selects, switch, clear link and count above a filtered list | none |
| Tooltip | A text bubble under its anchor. A touch screen hides a plain one | interactive, which stays open for a link |
| Panel | A bordered tinted card that holds one block of a page | none. Takes `as` for the element |
| SectionHeading | The title of a section, with an optional sentence and optional actions | none. The content is the title. Takes `level`, `description`, `titleId` and an `actions` block, and no `title` prop |
| FormActions | The row of buttons that ends a form or a dialog | none. Takes `align` |
| CodeBlock | A dark block of code or a command, with a header label and a copy button | none. Takes a `meta` block for a header marker and a `tail` block for markup after the code. A long line scrolls sideways and the right edge fades while more text lies past it, with no arrows. `:wrap="true"` wraps every line instead, for text that a person approves or pastes into a file |
| CopyButton | A button that copies a text and shows that it did. It owns the `clipboard` controller | text, icon. Tones light, chrome |
| Avatar | The first letter of a name, or an icon, in a disc or a rounded square | tones accent, tint, ink, danger, chrome. Sizes xs, sm, md, lg. Takes `shape` and `presence` |
| Switch | An on/off toggle on a native checkbox, with an optional label and help line | none. Takes `name`, `id`, `checked`, `disabled`, `label` and `help`. `fieldView` draws a Symfony checkbox field |
| Stepper | The progress strip of a short flow. Props `steps` (translated labels), `current` (from 1) and `complete`. It carries `data-wizard-step`, and the current step has `aria-current="step"` | done, current, upcoming |
| RelativeTime | A moment as a short age such as 2h ago, or as a date, in a `time` tag with the full timestamp as its title | modes relative, date, datetime |
| Icon | The size of a `ux:icon` tag. A class scale, with no component to render | xs (3), sm (3.5), md (4), lg (5), and xl (8) and 2xl (12) for an empty-state icon. Write `class="lp-icon lp-icon--sm"` |
| DataTable | A list of one-line rows under a header | No variants. A `modifier` sets the column grid, `label` names the table. A `header` block replaces the header cells. A table that scrolls sideways draws arrows over the header and a fade at each hidden edge. A cell with the class `lp-data-table__cell--wrap` wraps its text and may hold a second line in `lp-data-table__sub`. A cell with `lp-data-table__cell--code` sets its text in monospace |
| Chart | A metric as a line, bars, stacked bars, 100% stacked bars, a donut or a number, with a legend, a hover card and a closed table | One variant for each type: line, bars, stacked-bars, percent-stacked, donut, number. Takes `layout` (a `LineLayout`, `BarLayout`, `DonutLayout` or `NumberLayout`), `labels` (the series names by position, escaped), `id` (the hover card id prefix) and `label`. The `chart-hover` controller shows the cards. Every type except number draws a `Ds:DataTable` under the plot, unless `table` is false. The previous period is a dashed line, on a line chart only |
| GraphTile | A saved graph on the Dashboard: grip, name, settings line, menu and chart, or a broken state | One variant for each chart type, `broken` and `slow`. Takes `name`, `settings`, `state` (ready, broken or slow), `legend`, `grip`, `brokenTitle`, `brokenBody`, `public` and `publicLabel`. A true `public` ends the settings line with a lime `Ds:Tag`. The `actions` block holds the menu, the `rename` block holds a form that replaces the name, and the `footer` block holds the buttons of a broken or slow tile. The content is the `Ds:Chart` |
| Menu | A panel of links or actions that opens under a trigger, with headings, groups and dividers | light, chrome |
| SplitButton | A button whose main part acts and whose chevron opens a menu of the other actions. Takes `id`, `toggleLabel`, `variant`, `size`, `menuSize` and `align`, a `main` block and a `content` block. Without a main button the toggle is a whole button with its label. Without rows the main button stands alone | none |
| Disclosure | A native `details` element with a caret summary and a body. The body folds with a CSS-only animation when the visitor allows motion | `caret`: `end` or `none`, start by default. Takes `open`. A `summary` block holds the summary. With `none`, the page can draw its own icon with the class `lp-disclosure__caret` inside the summary, and it turns when the section opens. Other attributes, such as `data-controller="details-memory"`, go to the element |
| ValueRow | A label with a control or a read-only value, an optional help mark and a meta line | none. Takes `label`, `text` (the read-only value), `help`, `helpLabel` and `helpId`. A `meta` block and a `footer` block are optional |
| RangeStrip | A range and a point on a full-width track line, around a dashed baseline line on a shared scale, as a hidden inline SVG. A page gives the same facts as text | none. Takes `low`, `point`, `high` and `baseline`, each a position from 0 to 100, and an optional `label` that names the line under it. A range of zero width draws no band |
| Choice | A checkbox or radio with its label, framed like a field so the whole row is the target | `top` aligns the control with the first line of a row that wraps. The content holds the input and the text. `as="div"` draws a `div` for a row that holds its own label. Other attributes go to the root, and every row carries `data-ds-choice` |
| ActionForm | A form that posts with a CSRF token and holds one button. Takes `action`, `token` (the registered CSRF id) and `frame` | none |
| BrandMark | The logo square and the brand name. Sizes sm and md. `:markOnly="true"` draws the square alone | none |
| NavItem | One link of the sidebar. Props `url`, `icon`, `label`, `active` and `count`. Its content adds anything after the label | none |
| Breadcrumbs | The trail in the top bar. Prop `items`, a list of `{label, url}`. The last item is the current page and takes no link. Its content adds anything after the list, such as a version pill. A page fills the `topbar_crumbs` block with it and never starts the trail with the project name | none |
| AuthShell | The frame of the sign-in, sign-up and install pages. It has no Twig component: `@Account/auth_base.html.twig` draws it with the `lp-auth` classes, and a page fills the `auth_body` block. `lp-auth__action` makes a submit button fill the card | none |
| MarketingShell | The frame of a public page for a signed-out visitor: the site bar, the page body and the site footer. It has no Twig component: `templates/marketing_base.html.twig` draws it, and a page fills `block body` | none |
| PageHeader | The heading row of a page: the title, an optional description and a block of actions | workshop, which gives the title the workshop size |
| SplitView | A master-detail page: a held header over a list pane beside a detail pane | none |
| ListRow | One row of a list: an icon, a title, an optional subtitle and a meta line | none. The state current marks the open row |
| Workspace | The page container: the frame that holds the content of a page | narrow, for a form page, and full, which drops the width cap |
| SettingsLayout | A settings page: the page header, a section navigation and the content column | none. The state active marks the open section |
| Drawer | A panel that slides in from the right edge. The `modal` controller opens it | none |

The Drawer takes the named blocks `header`, `body` and `footer`, and draws a band only for a block that holds content. The prop `loading` takes a translated text. Set, the header stays, a loading line replaces the body and the footer is left out. The block `content` replaces all three, for a drawer that fills the dialog itself, such as the card drawer. The card drawer draws its own loading state with the `lp-drawer__header`, `lp-drawer__title` and `lp-drawer__loading` classes, so the drawer keeps a header and a close button before the card arrives. The opener names the title in `data-drawer-title`. Pass the target attribute of the controller that opens it, such as `data-modal-target="dialog"`. A drawer that loads a Turbo frame on opening pairs the `modal` controller with `lazy-frame`, which shows the loading and error states around the frame. A controller with more states than that calls `LazyFrame` from `assets/lib/lazy_frame.js`. Its CSS is `assets/styles/components/drawer.css`.

The Sheet takes the props `title`, `backLabel` and `closeLabel`, and its content is the body. Wrap the trigger and the sheet in `data-controller="sheet"`, and open it with `click->sheet#open`. The `sheet` controller extends `modal`, so it keeps the Escape, backdrop, focus and stream-hold behaviour of a dialog. A sheet that drills down holds one element per view with `data-sheet-view="name"`. A button with `data-action="click->sheet#show"` and `data-sheet-view-param="name"` shows a view, and the back button in the header returns. Its CSS is `assets/styles/components/sheet.css`.

A `Ds:NavItem` icon is a prop, so `bin/console ux:icons:lock` cannot read it. Import a new sidebar icon by hand with `bin/console ux:icons:import lucide:<name>`.

The PageHeader takes `title`, `description`, `variant` and `titleClass`, and a named `actions` block that draws after the title block. Its CSS is `assets/styles/components/page-header.css`. It also holds the `lp-workspace-title`, `lp-workshop-title` and `lp-workspace-desc` rules.

```twig
<twig:Ds:PageHeader :title="'documents.title'|trans" :description="'documents.description'|trans">
    <twig:block name="actions"><twig:Ds:Button variant="primary">New</twig:Ds:Button></twig:block>
</twig:Ds:PageHeader>
```

The SplitView draws the page root, `lp-split-page`, and takes any attribute, such as a Stimulus `data-controller`. The page writes the `lp-split-region`, `lp-split-view` and `lp-split-pane` classes inside it by hand, because each page puts its own controller on the region. A page with a header writes the header first, then the region. Its CSS is `assets/styles/components/split-view.css`.

```twig
<twig:Ds:SplitView width="full">
    <div class="lp-split-region">
        <div class="lp-split-view">
            <div class="lp-split-pane">{# the list #}</div>
            <div class="lp-split-pane">{# the detail #}</div>
        </div>
    </div>
</twig:Ds:SplitView>
```

The Workspace takes `width`, which is `default`, `narrow` or `full`, and wraps the whole page body. Its CSS is `assets/styles/components/workspace.css`. A page keeps its own marker class beside it, such as `lp-redesign-settings`, for rules that style page-only parts. A page never restyles a design system part: write no rule such as `.lp-redesign-settings .lp-btn`. A split page passes `width` to the SplitView instead, which then draws the same frame.

```twig
<twig:Ds:Workspace width="narrow" class="lp-redesign-settings">
    <twig:Ds:PageHeader :title="'rename.title'|trans" />
</twig:Ds:Workspace>
```

The shell has one width option. A page whose frame must reach the window edge, such as the board, sets `{% block shell_width %}full{% endblock %}`, which adds `lp-shell--full`. Every page has a white ground. A page whose main column must clip its overflow sets `{% block main_surface %}` to `fill`.

The ListRow takes `title`, `subtitle`, `tag` and `current`, and the named blocks `icon` and `meta`. Other attributes go to the row. An attribute with an `icon:` prefix goes to the icon span. The `lp-list-row__flag` class marks one item of the meta line, such as a blocking mark. Its CSS is `assets/styles/components/list-row.css`.

```twig
<twig:Ds:ListRow :title="row.title" :current="true" href="{{ path('app_home') }}" icon:data-kind="question">
    <twig:block name="icon"><twig:ux:icon name="lucide:circle-help" /></twig:block>
    <twig:block name="meta"><span>Loupe</span></twig:block>
</twig:Ds:ListRow>
```

The SettingsLayout takes `title`, `description`, `items`, `navLabel` and `columns`, and its default block holds the content. Each item is a hash of `label`, `url`, `icon` and `active`. `columns` gives the content its own column width. The component renders the PageHeader, so a page never writes the heading again. Below the `lg` width the navigation is a sideways strip with the same arrows as the tabs. Its CSS is `assets/styles/components/settings-layout.css`. Write each panel of the content as a Panel inside the block.

`@Account/_settings_layout.html.twig` and `@Project/_settings_layout.html.twig` build the items of the account and the project settings and render the component. A settings page extends one of them and fills the `settings_section` and `settings_content` blocks. The icon names of the items are plain strings, so `bin/console ux:icons:lock` cannot read them. Import a new one with `bin/console ux:icons:import`.

Write a button like this:

```twig
<twig:Ds:Button variant="primary" size="sm" type="submit">Save</twig:Ds:Button>
<twig:Ds:Button variant="ghost" href="{{ path('app_home') }}">Back</twig:Ds:Button>
```

The component passes every other attribute to the element and appends your `class`. An `href` renders a link. A Symfony form button draws its own tag, so give it the classes with `ds_button_class('primary')`:

```twig
{{ form_widget(form.save, {attr: {class: ds_button_class('primary')}}) }}
```

Write the feedback parts like this:

```twig
<twig:Ds:Flash severity="error" :dismissLabel="'flash.dismiss'|trans">{{ message }}</twig:Ds:Flash>
<twig:Ds:EmptyState icon="lucide:inbox" :title="'x.empty'|trans" :body="'x.empty.body'|trans" />
<twig:Ds:Badge :status="document.status.value">{{ label }}</twig:Ds:Badge>
<twig:Ds:Tag tone="amber">{{ label }}</twig:Ds:Tag>
<twig:Ds:StatusChip modifier="ok" :label="'x.state'|trans" :reason="reason" />
```

A Tag takes `as="li"` inside a list, and `:raised="true"` on a darker surface, such as `surface-3`. A plain or neutral raised tag takes the `surface-1` fill, and a colour tone keeps its fill. A StatusChip takes `:dot="false"` for no dot, and `as="button"` for a chip that toggles a panel.

Write a dialog, tabs, pagination and a tooltip like this:

```twig
<twig:Ds:Dialog size="document" aria-labelledby="edit-title" data-action="cancel->modal#close">
    <h3 id="edit-title" class="lp-dialog-title">Edit</h3>
</twig:Ds:Dialog>

<twig:Ds:Tabs class="lp-analytics-tabs" aria-label="Sections">
    <a class="lp-tabs__tab" href="{{ path('app_home') }}" aria-current="page">Home</a>
</twig:Ds:Tabs>

<twig:Ds:Pagination route="app_projects" :page="page" :totalPages="totalPages" :pageList="pageList" />

<twig:Ds:FilterBar :action="path('app_projects')" :search="{id: 'q', name: 'q', value: query, label: 'Search', placeholder: 'Search'}" clearHref="{{ path('app_projects') }}" clearLabel="Clear" count="3 projects" />

<twig:Ds:CodeBlock label="Terminal" text="npm install" copyLabel="Copy" copiedLabel="Copied!" />

<twig:Ds:Tooltip id="why-1">The reason.</twig:Ds:Tooltip>
```

The dialog sets `data-modal-target="dialog"` itself. The tabs take `tag="div"` for a tab list that is not a navigation, and `variant="segmented"` for a pill group. A strip that is not segmented draws an arrow at each hidden edge. `arrows="scroll"` is the default and scrolls the strip. `arrows="step"` draws both arrows and leaves them to the page, which toggles their `hidden` state and listens for the `overflow-cue:step` event. The segmented pill group never scrolls and draws no arrows. A segmented switch that changes a setting uses buttons with `aria-pressed`. The pagination draws nothing when there is one page. The filter bar draws a GET form with the `autosearch` controller when you pass `action`. Its body holds the selects of the first row, and a `secondary` block holds hidden fields and selects that wrap. A select inside the bar takes the compact look from the bar. Outside a bar, `Ds:Select` and `Ds:Input` take `compact`. The code block draws a header label, the text, and a copy button of the same text. Pass `:copy="false"` for a block with no button. A line that is wider than the block scrolls sideways, and the right edge fades while more text lies past it. A table that scrolls sideways draws "‹" and "›" over its header and a fade at each hidden edge. The Analytics tables use the `lp-table-cue` classes for the same look. A copy button outside a block takes `variant="icon"` for an icon-only button. The admin pages keep their own copy buttons. The feature that owns the anchor decides when a tooltip shows. A tooltip that holds a link takes `:interactive="true"`, and its anchor needs the `interactive-tooltip` controller, so use a StateMark for it. The shared tooltip of card and pull request links is the one other use: `templates/base.html.twig` holds one popover Tooltip with no link inside it, and the `reference-link` controller fills its title and state lines from the `data-ref-tooltip-*` attributes of the hovered link.

Write a menu like this:

```twig
<twig:Ds:Menu id="row-menu" align="start" size="md">
    <twig:block name="trigger">
        <twig:Ds:Button type="button" variant="ghost" aria-expanded="false" aria-controls="row-menu"
                data-popover-target="trigger" data-action="click->popover#toggle">More</twig:Ds:Button>
    </twig:block>
    <twig:block name="content">
        <twig:Ds:MenuHeading>Open in</twig:Ds:MenuHeading>
        <twig:Ds:MenuItem :href="path('app_home')" :current="true">Home</twig:Ds:MenuItem>
        <twig:Ds:MenuDivider />
        <twig:Ds:MenuItem type="submit" form="row-form">Delete</twig:Ds:MenuItem>
    </twig:block>
</twig:Ds:Menu>
```

The menu holds the `popover` controller. Its trigger carries the three `data-popover-target`, `data-action` and `aria-*` attributes, because the trigger markup is the caller's. The props are `tone` (light or chrome), `align` (end, start or stretch), `direction` (down or up), `size` (sm, md or lg), `density` (compact, flush or roomy), `live` and `as`, the element of the panel. The `live` option makes the panel a listbox that a text field opens and a controller of the page fills, such as the search list of the top bar. A live menu holds no `popover` controller, and its trigger block holds a field with `role="combobox"` and `aria-controls`. A form panel takes its `method` and `action` in `:panel`. A MenuItem is a link with `href` and a button without it. A MenuGroup holds a run of related rows. Its `heading` prop draws a MenuHeading, and its `moreLabel` prop puts the rows of the `more` block behind a "show more" row. The mobile review bar and the review filter stay outside the component, because one opens sheets and the other is a `<details>` element.

Write a split button like this:

```twig
<twig:Ds:SplitButton id="item-actions" :toggleLabel="'inbox.thread.other_actions'|trans" menuSize="lg">
    <twig:block name="main">
        <twig:Ds:Button variant="primary" size="sm" type="submit">Resume the run</twig:Ds:Button>
    </twig:block>
    <twig:block name="content">
        <twig:Ds:MenuItem role="menuitem" href="/card">Open the card</twig:Ds:MenuItem>
        <twig:Ds:MenuItem role="menuitem" aria-disabled="true">Start session</twig:Ds:MenuItem>
    </twig:block>
</twig:Ds:SplitButton>
```

The split button holds the `split-button` controller, which also moves between the rows with the arrow keys. It draws the toggle itself, so the caller writes only the main button and the rows.

Write the state of a card like this:

```twig
<twig:Ds:StateMark kind="stuck" :label="'board.card_state.stuck'|trans">{{ reason }}</twig:Ds:StateMark>
<twig:Ds:StatusBox kind="stuck" :title="'board.card_state.status'|trans" :chip="chip" :lead="lead" :fields="fields" :others="others" :othersTitle="'board.card_state.others'|trans" />
```

`kind` is `stuck`, `needs-you`, `working` or `waiting` for both blocks. The content of a StateMark is its tooltip. The chip of a StatusBox holds the state and how long it has held. Each entry of `fields` has a `label` and a `value`, and `wide: true` gives a sentence the full width. A StatusBox takes `fields`, `others` and `othersTitle` as optional props, and draws nothing for a prop that is empty.

### The form parts

`FormField` draws a Symfony form field with its label, widget, hint and errors. Pass `kind` for a select or a textarea, and `attr` for the attributes of the widget:

```twig
<twig:Ds:FormField :fieldView="form.title" :widgetAttr="{placeholder: 'Title'}" hintText="Shown on the board" />
<twig:Ds:FormField :fieldView="form.color" widgetKind="select" />
```

Give `FormField` no `field` and it wraps your own body. `as="fieldset"` draws a fieldset.

A plain field uses `Input`, `Select` or `Textarea`. A Symfony widget in a custom layout takes the classes from functions, because it draws its own tag:

```twig
{{ form_label(form.name, null, {label_attr: {class: ds_label_class()}}) }}
{{ form_widget(form.kind, {attr: {class: ds_input_class('select')}}) }}
<twig:Ds:FieldErrors :fieldView="form.kind" data-field-errors="kind" />
```

`just gamache` blocks a template that writes `lp-input`, `lp-select`, `lp-textarea`, `lp-label`, `lp-form-field`, `lp-field-errors` or `lp-form-hint` by hand.

### The page parts

A page part is the frame of a page. It sits in the `layout` group of the catalog. The catalog entry names its root class, and its export wrapper draws the inner structure.

| Part | Use | Root class |
|---|---|---|
| AppShell | The frame of every signed-in page: the sidebar, the top bar and the main column | `lp-app` |

`templates/base.html.twig` draws the app shell. It stays there, because the sidebar reads the current user, the current project, the feature flags and the routes. The CSS lives in `assets/styles/components/shell.css`, which `app.css` and `design-system.css` both import.

The export wrapper in `templates/Module/DesignSystem/export/layout/AppShell/` is a second copy of that markup. It holds the nav links with their English labels and draws the icons as inline SVG. `ExportDesignSystemHandlerTest` keeps the copy in step: every shell class and every `nav.link.*` key of `base.html.twig` must appear in the wrapper. The wrapper must also hide each part that `base.html.twig` shows only inside `{% if project %}`: a sidebar part behind `hasProject`, and a top bar part behind `onProjectPage`. It must hide each link that `base.html.twig` gates with `is_feature_enabled()` or `is_granted('ROLE_ADMIN')` too. The top bar search field belongs to that markup: the wrapper draws its field and icon form, and `lp-topsearch--compact` turns the field into the icon when the `actions` prop is set. Change both files when you change the shell markup.

The wrapper takes these props: `projectName`, `projectPage`, `active` (the name of the current nav link), `crumbs`, `meta`, `actions`, `userName`, `counts`, `projects`, `features` and `admin`. The app reads two projects. The sidebar shows `sidebar_project()`, which is the last project visited on a page outside a project. The top bar reads `current_project()`, which is null there. `projectName` is the sidebar project, and `projectPage={false}` hides New work on a page outside a project. Pass `projectName={null}` when there is no sidebar project. The wrapper then also hides the project switcher, the project nav and Project settings. `features` names the flags that are on, such as `{ inbox: true }`, and each flag is off by default. `admin` shows the Admin link. `projects` lists the projects of the switcher as `{ name, documentCount }` entries, and the entry named `projectName` gets the current marker. The page goes in as the children:

```jsx
<AppShell projectName="Acme" active="board" crumbs={['Acme', 'Board']} userName="riley@example.com">
  <h1>Board</h1>
</AppShell>
```

These are the documented shell classes.

| Class | What it is |
|---|---|
| `lp-app` | The root. A flex row that fills the window, with the dark chrome colour |
| `lp-sidebar` | The left rail. `lp-sidebar--drawer` makes it a slide-in drawer below the `lg` breakpoint, and `lp-sidebar--open` opens it |
| `lp-sidebar__close` | The button that closes the drawer |
| `lp-sidebar__brand` | The link around the `Ds:BrandMark` logo lockup |
| `lp-sidebar__switcher` and its `__avatar`, `__text`, `__label`, `__name`, `__caret` parts | The button that shows the current project |
| `lp-switcher` | The wrapper of the switcher button and its panel |
| `lp-switcher__panel` | The list of projects that drops under the button |
| `lp-switcher__item` and its `__avatar`, `__text`, `__name`, `__count`, `__check` parts | One project in the panel |
| `lp-switcher__all` and `lp-switcher__all-glyph` | The link to all projects |
| `lp-sidebar__nav` | A group of links. `lp-sidebar__nav--secondary` is the group at the bottom |
| `lp-sidebar__nav-label` | The heading of a group. `--spaced` adds space above it |
| `lp-sidebar__link` | One nav link. `--active` marks the current page, and `__label` holds its text |
| `lp-sidebar__pill` | A count at the end of a link. `--amber` is the colour for something that waits on you |
| `lp-sidebar__spacer` | Pushes the bottom group down |
| `lp-sidebar__account` and its `__avatar`, `__text`, `__name`, `__logout-form`, `__logout` parts | The signed-in user and the log out button |
| `lp-scrim` | Dims the page behind an open drawer |
| `lp-shell` | The column to the right of the sidebar. It holds the top bar and the main column. `--full` drops the frame inset |
| `lp-topbar` | The bar above the page |
| `lp-topbar__menu` | The button that opens the drawer |
| `lp-topbar__lead`, `__trail`, `__crumb`, `__sep`, `__here` and `__meta` | The breadcrumb and the short line after it |
| `lp-topbar__global-actions` | The tools at the right end of the bar |
| `lp-topbar__new-work` and its `__label` part | The New work button. It is a `Ds:Button` with this class added. Below 1024 px the label stays for screen readers only |
| `lp-main` | The main column. It is the only scroll container of the page. `--fill` makes it a column that clips its overflow |
## The marketing shell

A public page for a signed-out visitor extends `templates/marketing_base.html.twig`. The base draws the site bar (`landing/_nav.html.twig`), the page body and the site footer (`landing/_footer.html.twig`) inside `lp-home`. A page fills `block body`, or swaps `marketing_header`, `marketing_main` and `marketing_footer` when it draws its own. Every link of the bar and footer is a full address, because the docs pages draw the same two templates. A signed-in visitor gets the app shell instead.

The shell is a base template with page blocks, so it has no Twig component. Its catalog entry has no template, and the `lp-landing` classes are documented here.

Every public footer takes the privacy, terms and AI policy links from `templates/_legal_links.html.twig`:

```twig
{% include '_legal_links.html.twig' with {class: 'lp-landing-footer__link'} only %}
{% include '_legal_links.html.twig' with {class: 'lp-home-footer__link', listItem: true} only %}
```

## The sign-in shell

Every sign-in, sign-up, password reset, install and consent page extends `@Account/auth_base.html.twig`. The base draws the topbar with the brand mark, one centred card and the footer, through the classes of `assets/styles/components/auth-shell.css`. The footer lives in `@Account/_auth_footer.html.twig`, which the styleguide specimen also draws. A page fills the blocks `title`, `topbar_nav` and `auth_body`. A page that needs a wider card sets `{% block auth_shell_class 'lp-auth__card lp-auth__card--wide' %}`.

The forms in the card use the app form parts, `Ds:FormField`, `Ds:Input`, `Ds:Label` and `Ds:Button`, like any other form. Give the submit button `class="lp-auth__action"` so it fills the card.

## The email layout

Every email extends `templates/email/_layout.html.twig`. The layout holds the stylesheet inlining, the doctype, the brand, the card and the footer. An email fills three blocks: `title`, `content` and `footer`.

```twig
{% extends 'email/_layout.html.twig' %}

{% block title %}{{ 'x.email.title'|trans }}{% endblock %}

{% block content %}
    <h1>{{ 'x.email.heading'|trans }}</h1>
    <a href="{{ url }}" class="btn">{{ 'x.email.cta'|trans }}</a>
{% endblock %}

{% block footer %}
    {{ 'x.email.footer'|trans }}
{% endblock %}
```

An email has no catalog entry or styleguide specimen. It gets its styles from `email.css` and holds its own copy of the brand mark, because no app stylesheet reaches an email client.

## The Design System artifact copy

The Design System artifact "Loupe Design System" holds a copy of the design system. The app repository is the source of the copy.

Run this command to write the copy into a directory:

```bash
bin/console app:design-system:export <dir>
```

The command prints each path it wrote, relative to the directory, one per line.

| Path | What it holds |
|---|---|
| `design-system.json` | The description of the design system, without the bookkeeping keys of the artifact |
| `tokens.json` | The tokens as a list, and the font files they name. The artifact makes `tokens.css` from it |
| `README.md` | This page |
| `components/<Name>/` | A `README.md`, a `<Name>.d.ts` type file and one `preview.html` card for each catalog entry |
| `components/bundle.js` and `components/bundle.css` | The React wrappers, and the Tailwind build with the real `lp-` rules, the base resets, the motion tokens and the two shadows built from colours |
| `components/index.d.ts` | The types of all components |
| `fonts/` | The font files |

The command builds `components/bundle.js` with esbuild. Node and esbuild are in the dev PHP image.

The wrappers write the same class names as the Twig components. A wrapper adds no style of its own.

A component with an inner structure, or a Twig prop that is true or false, sets `export` on its catalog entry. The Input, Tag, Tooltip, Textarea, Flash, CodeBlock, EmptyState, SectionHeading, Pagination, StatusChip, StateMark and StatusBox are core examples, and a sidebar is a `layout` one. The value names a folder under `templates/Module/DesignSystem/export/<group>/`. The folder holds the hand-written `component.jsx.twig`, `component.d.ts.twig`, `component.prompt.md.twig` (the component README) and `demo.jsx.twig` of the part. The export renders those files in place of the generic templates.

The generic wrapper names its modifier prop after the Twig prop. The `modifierProp` field of the entry holds that name, `variant` by default: Avatar uses `tone`, Badge uses `status`, Dialog uses `size`, and StatusChip uses `modifier`. The old `variant` name does not work on those components. An entry with `takesAs` set also takes an `as` prop, as the Twig component does. Flash takes `severity` the same way. `SimpleComponentParityTest` compares each of these wrappers with its Twig component.

The SectionHeading wrapper takes its title as the children, with no `title` prop, and always draws the actions block. The Pagination wrapper takes data in place of a route name: `page`, `totalPages`, an optional `pageList` with `null` for a gap, and an optional `hrefFor(page)` that returns `#` by default. Its labels are the English texts of the app, so they do not follow a translation change. The EmptyState wrapper takes its `icon` as an inline SVG element.

The StatusChip, StateMark and StatusBox wrappers draw the inner parts of their Twig components: the dot, the help icon and the tooltip of a chip, the icon and the tooltip of a mark, and the head, the facts and the list of other states of a box. Each draws its icons as inline SVG. The artifact loads no Stimulus, so the StateMark wrapper opens and places its tooltip with its own listeners. `StatusComponentsParityTest` compares the classes of each wrapper with its Twig component.

`demo.jsx.twig` draws the part in its own preview card. An entry with no folder uses `default.demo.jsx.twig` for its card. An entry with no Twig component sets `template` to null.

Each entry gets its own card, so the artifact shows only that component as its preview. The `viewport` field of the entry sets the size of the card and of its starting point, `700x150` by default. Set a larger value for a component whose demo is taller.

The command never writes `ds-mount.js` or `tokens.css`, because the artifact keeps its own. It never writes the bookkeeping keys of `design-system.json`: `createdOnFiles`, `lastChange`, `assetGroups`, `blobs`, `groups` and `sections`.

The owner publishes the files with the `loupe-design-rebuild` skill and the `Artifact` tool. The skill merges the exported `design-system.json` into the existing one and keeps those keys. A headless worker has no `Artifact` tool, so it leaves the artifact as it is.

The command does not copy icons. A wrapper that needs icons draws them as inline SVG, as the AppShell wrapper does.

## The rules

1. Write no arbitrary value. Use a token or a named Tailwind scale step. `NoArbitraryValuesCheck` enforces this in `just gamache`.
2. Snap an off-scale value to the nearest token. A change to a token is a change to the system.
3. Use a building block from the catalog. Write no raw markup for a block that the catalog lists.
4. When a building block does not fit, change the block. A change to its look or behaviour goes into the block, as an option, size or state. Its position on the page stays a page rule.
5. Add no new building block unless a card asks for one.

Read `project-frontend` for the full conventions of CSS, Stimulus and Turbo.

## Related pages

- [Development](development.md)
- [Architectural priorities](architectural-priorities.md)

`just gamache` blocks a template that writes `lp-btn`, `lp-flash`, `lp-empty-state`, `lp-badge`, `lp-tag`, `lp-status-chip`, `lp-dialog`, `lp-tabs`, `lp-pagination`, `lp-list-filters`, `lp-code-dark`, `lp-copy-button`, `lp-tooltip`, `lp-menu`, `lp-brand`, `lp-drawer` or `lp-sheet` by hand. It also blocks the `lp-filter-*` classes the filter bar replaced.
