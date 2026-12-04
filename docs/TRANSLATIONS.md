# Translating Jellydash

You can ask for Jellydash in your language, suggest a better word or help check a screen you use. A comment in your own language is enough. I’ll take care of the files. [Ask about a language on GitHub](https://github.com/themartz90/jellydash/discussions/categories/general-discussions)

**Missing your language?** Tell me its name and, if it matters for the wording, which regional variety you use. A request on its own is welcome. If you’d also like to try a draft, mention a screen you know well.

**Found an awkward phrase?** Tell me the language, where you saw it, the words on screen and what you’d say instead. If it’s a button, mention what clicking it does. For a count, include the number you saw. A screenshot or the Jellydash version can help me find it. Please hide any private server, user or media details in screenshots.

**Happy with the wording?** Tell me what you checked. For example, “I checked the Czech confirmation for deleting a Seerr request. It was clear to me that the library files would stay.” That lets me record exactly which message someone has seen. Checking one dialog is enough.

## What happens to your feedback?

For a new language, I can put together a first draft. If you’ve offered to review it, I can share a screenshot or a test build so you can see the words next to the controls. A sign-in screen is a quick place to start. For a confirmation, it helps to know whether the wording makes the consequences clear before you press the button.

For a correction, I’ll look up the message, check where else it appears and test the change. I can reply in the same conversation with the revised screen or the version that includes it. If two people use different terms, an example of what each term means in that part of the app helps me choose.

## If you prefer to edit the files

The English source is in `locales/en/`. Each JSON file covers a part of the app, such as History. Look up the English phrase, then find the same key under your language directory, for example `locales/de/history.json` for German. Read the source note and look at the screen where the message appears.

Edit the translated `text`, or each entry under `forms` for a plural. Keep named placeholders such as `{count}`. You can move them to suit the language. Set `status` to `draft` when adding an unreviewed translation or changing previously reviewed wording. A native speaker can mark an entry `reviewed` after checking its wording in context, including its plural forms.

Run these commands from the project root after installing the Composer dependencies. Substitute the locale and key you edited.

```sh
php bin/check-catalogs.php stamp cs now_playing.stream_count
php bin/check-catalogs.php --complete=cs
```

The first command records which English source the translation matches. It preserves the wording and review status. The second checks Czech translation coverage. Use `php bin/check-catalogs.php --complete-all` before submitting a feature or a change to the English source. It checks every registered language. To see which entries still need a native review, run `php bin/check-catalogs.php --reviewed=cs`.

## Adding or changing a message

When a feature adds wording to the public UI, include the English message and a translation for every language in the picker in the same change. Use its key wherever that message appears, including live updates and accessible labels. Translate from the screen or its template and handler. For example, Seerr has separate confirmations for deleting a request and removing files from a library. A translator needs to know which action the button performs. Add a short note to the English entry when that distinction would be hard to infer.

Declare named parameters in `params`. For plurals, set `plural` to the numeric parameter and supply each language's forms. The stream count in `locales/en/now_playing.json` and its Czech counterpart are a working example.

Run `php bin/check-catalogs.php` after editing English text, parameters or context notes. It lists missing and outdated translations. Check each affected entry against the new source, edit it if needed and stamp that key. If the meaning changed, return the entry to `draft` until someone checks the new meaning in context. Keep any wording a speaker has already corrected when it still fits. An outdated entry falls back to English until it has been checked and stamped. Leave server names, media titles and other user data as supplied.

For the in-app “What’s new” dialog, write the English release highlights once in the release JSON. Copy its title, summary, highlights and link labels into the versioned entries in `release_dialog.json` and translate them in each language. Keep the URLs in the release JSON. If the full translation for that version is missing or out of date, the dialog displays the English release.

## Setting up a language in the repository

Register the language in `src/I18n/LocaleRegistry.php` with its language code, formatting locale, name in that language, and cardinal plural categories. Create a directory under `locales/` using the language code and the English domain filenames. Each entry needs its key, status and translated text or forms. The stamp command adds the source fingerprint.

The picker sorts by the language name automatically. The registered code also works as the `APP_DEFAULT_LANGUAGE` setting. Include the code in the README when adding a language. To show a flag beside its name in Settings, add the local SVG and map it in `templates/_language_picker.twig`. The bundled flag sources and license are listed in [the third-party notices](../THIRD_PARTY_NOTICES.md#flag-icons).

Check the new locale with `--complete=CODE`. On an installation with PHP Intl enabled, select it in the language picker and try a page that refreshes, a count of one and a count of several, and a narrow screen. If the language uses a different script, check the text direction and that the fonts display its characters. When editing a message used in the monthly recap image, export the PNG and check the wording there too.
