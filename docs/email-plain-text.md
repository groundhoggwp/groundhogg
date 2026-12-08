# Email plain text

Every email is sent with a plain text part next to the HTML. Some people read it, and some clients
take the inbox preview from it, for example when a sending service such as SMTP2GO rebuilds the
MIME tree around the HTML. So it has to read well as it is: no Markdown syntax, and it starts with
something worth previewing.

## Where it comes from

- **Block emails.** The editor writes the plain text when it saves, into the `plain_text` column of
  `gh_emails` (passed through `email_kses()`). Each block's `plainText()` gives its text, wrapped in
  its comments, `<!--type:id {json}-->text<!--/type:id-->`, so dynamic blocks (posts, query loops,
  global blocks, add-on blocks such as products and carts) can still be filled in when the email is
  sent. Most blocks use `extractPlainText()` on their HTML.
- **Emails written through the abilities.** `Email_Block_Renderer::plain_text()` makes the same text
  in PHP. `block_plain_text()` handles the core types, a type added through
  `groundhogg/email/block_renderers` can give a `plain_text` callable (`$props, $renderer`), and
  anything else is `html2plaintext()` of the block's inner HTML. Keep the PHP output identical to
  the editor's `plainText()` for the same block.
- **HTML editor emails.** The editor saves `extractPlainText()` of the whole HTML when it changes
  (`setHTML()`).
- **Emails without saved plain text**, like very old ones, get it from their content at send time,
  through `Email::strip_html_tags()`.
- **The preferences and email archive link emails** (`templates/preferences.php`) aren't `Email`
  objects. Their plain text is `markdown_to_plain_text( html2plaintext( $message ) )`.

## The format that's saved

`extractPlainText()` in `email-block-editor.js` and `Groundhogg\html2plaintext()` in PHP write the
same thing:

- Bold, italics, strikethrough, code and headings are just their words. No `**`, `_`, `~~`,
  backticks or `#`.
- Paragraphs and headings start after a blank line. Divs, tables, rows and cells start on a new
  line, so the columns of a layout table don't run together. A `<br>` is a line break.
- Lists are `- item` and `1. item`, with a blank line after the list.
- A divider is `---`.
- Links and images stay Markdown: `[text](url)`, `![alt](src)` and `[![alt](src)](url)`, with the
  `href` and `src` as written.
- What isn't shown is left out: the `<head>`, `<style>`, `<script>`, `<noscript>`, `<template>`,
  `<iframe>` and embeds, and comments, such as Outlook's `<!--[if mso]>` ones. A hidden preheader
  `<div>` is text, so it's kept, usually as the first line.

Links and images stay Markdown on purpose. When the email is saved, the URL is often still a merge
tag (`{confirmation_link}`, `#unsubscribe_link#`, `http://{unsubscribe_link}`), so rules like
"drop links that go nowhere" or "don't repeat a URL that's also the text" can only be applied once
the real URL is known, at send time. `[text](url)` is also never something a person would type, so
turning it into text there needs no guessing. Emphasis did need guessing (`__init__`, `# of items`,
`* Terms apply` are all real text), which is why it isn't written in Markdown at all.

Both walk the HTML as a tree, element by element, with the same rules, so a change to one is a
change to the other. In PHP that's `Groundhogg\Email_Plain_Text` (`includes/email/email-plain-text.php`):

- `WP_HTML_Processor::create_full_parser()` reads the HTML as a browser's `DOMParser` does, so a
  `<p>` or `<li>` left open is closed and what belongs in the `<head>` goes there.
- It doesn't support some misnested markup yet, like `<b><p>a</b>b</p>` or
  `<b><i>x</b></i>`, which is common in hand-written HTML. Then `WP_HTML_Tag_Processor` reads it as
  it's written, closing an open `<a>` when another starts, and a `<p>`, `<li>` or cell when the next
  one starts. The text can differ from the editor's there.
- `<` and `>` in the text stay encoded as `&lt;` and `&gt;`, so the text can't become a tag. The
  editor's text has them decoded.
- The tidying at the end uses the `u` flag. Without it, `\h` takes the `\xA0` byte of a UTF-8
  non-breaking space for a space and leaves invalid UTF-8 behind.

`html2markdown()` is still used for real Markdown, like the docs search and the outline the abilities
give of an email, but not for plain text: it turns a layout table into a Markdown table, keeps the
contents of styles and scripts, and DOMDocument encodes the braces of merge tags in an `href`.

## When the email is sent

`Email::get_merged_alt_body()`:

1. The saved plain text, or the content run through `strip_html_tags()` when there's none.
2. For block emails, dynamic blocks are rendered for `'plain'` (`Block_Registry::parse_blocks()`).
3. Merge tags, then the unsubscribe link. A merge tag that gives HTML and has no plain text version
   of its own is put through `html2plaintext()` (`Replacements::add()`).
4. `strip_html_tags()` again. It turns `<a>` into `[label](url)`, so links from merge tags end up in
   the same form.
5. `markdown_to_plain_text()`, unless `groundhogg/email/readable_plain_text` returns false:
   - Images are left out. A linked image becomes `alt (link)`, or is left out when its alt text
     says nothing (empty, `image`, `img`, `photo`, `picture`, or a logo).
   - Links become `text (url)`. When the text already is the address (the URL, an email address,
     a phone number, even written differently) it's said once. Links to `#anchor`s, and with any
     scheme other than `http`, `https`, `mailto`, `tel` and `sms` (like `javascript:`), are just
     their text. A link with no text and nowhere to go leaves nothing.
   - Entities are decoded except `&lt;` and `&gt;`, trailing spaces and stray `|` separators are
     tidied, and a `<` that could start a tag is encoded.
   - Nothing else is taken for Markdown. Underscores, asterisks and `#`s stay as typed.
6. The preheader goes first, followed by a blank line, unless the text already opens with it or
   `groundhogg/email/plain_text_pre_header` returns false.

A dynamic block's send-time `plain` callback should write the same format: `- ` list items, a blank
line after a list, links as Markdown, no emphasis.

## Plain text saved before 4.14

Before 4.14 the editor wrote bold, italics, strikethrough, code and headings in Markdown too. The
4.14 update queues `Groundhogg\Background\Rebuild_Email_Plain_Text`
(`includes/background/rebuild-email-plain-text.php`), which rebuilds it:

- Only emails with saved plain text and a `last_updated` before the task was queued. An email saved
  after that already has the new format.
- Block emails are re-rendered with `Email_Block_Renderer`. A block type the renderer doesn't know
  keeps its old text, found by its comments. If that text can't be found, or the content can't be
  read as blocks, the email is left alone.
- HTML editor emails are rebuilt with `html2plaintext()`.
- Only `plain_text` is written, so `last_updated` doesn't change.
- The footer is rebuilt from the current site settings, as re-saving the email in the editor would.

## Open

- Emails with a custom alt body (`alt_body` meta) aren't rebuilt. It's text people wrote
  themselves.
- WordPress's own emails sent through Groundhogg's `wp_mail()` (`includes/email/pluggable.php`)
  have no plain text part.

## Add-on blocks

EDD and WooCommerce (cart blocks) write their plain text in the same format and have PHP renderer
entries, so the 4.14 task rebuilds them with whichever version of the add-on is active when it runs.
Countdown Timers' block has no plain text. A new add-on block whose `plainText()` writes emphasis or
headings should drop them. Without a PHP renderer entry, its old text is kept until the email is
saved again.
