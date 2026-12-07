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
- **HTML editor emails** and older emails without saved plain text get it from their content at
  send time, through `Email::strip_html_tags()`.

## The format that's saved

`extractPlainText()` in `email-block-editor.js` and `Groundhogg\html2plaintext()` in PHP write the
same thing:

- Bold, italics, strikethrough, code and headings are just their words. No `**`, `_`, `~~`,
  backticks or `#`.
- Paragraphs and headings are separated by a blank line. A `<br>` is a line break.
- Lists are `- item` and `1. item`, with a blank line after the list.
- A divider is `---`.
- Links and images stay Markdown: `[text](url)`, `![alt](src)` and `[![alt](src)](url)`.

Links and images stay Markdown on purpose. When the email is saved, the URL is often still a merge
tag (`{confirmation_link}`, `#unsubscribe_link#`, `http://{unsubscribe_link}`), so rules like
"drop links that go nowhere" or "don't repeat a URL that's also the text" can only be applied once
the real URL is known, at send time. `[text](url)` is also never something a person would type, so
turning it into text there needs no guessing. Emphasis did need guessing (`__init__`, `# of items`,
`* Terms apply` are all real text), which is why it isn't written in Markdown at all.

`html2plaintext()` works around three things in `html2markdown()`:

- DOMDocument encodes the braces of a merge tag in an `href` (`%7Bunsubscribe_link%7D`), which would
  stop it being replaced, so they're decoded back in link URLs.
- It writes `PHP_EOL`, which is `\r\n` on Windows, so line endings are normalised.
- Its patterns use the `u` flag. Without it, `\h` takes the `\xA0` byte of a UTF-8 non-breaking
  space for a space and leaves invalid UTF-8 behind.

## When the email is sent

`Email::get_merged_alt_body()`:

1. The saved plain text, or the content run through `strip_html_tags()` when there's none.
2. For block emails, dynamic blocks are rendered for `'plain'` (`Block_Registry::parse_blocks()`).
3. Merge tags, then the unsubscribe link.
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

- Add-ons with blocks other than EDD and WooCommerce haven't been checked. A block whose
  `plainText()` writes its own emphasis or headings should drop them, and one with a PHP renderer
  entry gets rebuilt by the 4.14 task. Without one, its old text is kept until the email is saved
  again.
- Emails with a custom alt body (`alt_body` meta) aren't rebuilt.
