---
title: Pimcore Mail
description: Pimcore\Mail class methods and usage examples.
---

# Pimcore Mail

The `Pimcore\Mail` class extends [`Symfony\Component\Mime\Email`](https://symfony.com/doc/current/mailer.html#email-addresses)
and adds Pimcore-specific features.

When email settings are configured in `config/config.yaml`, initializing a `Pimcore\Mail`
object applies them automatically. Configure [email settings](./README.md#general-information)
before using `Pimcore\Mail`.

The `Pimcore\Mail` class automatically handles CSS embedding,
URL normalization, and Twig expression processing. All CSS files are embedded
into the HTML with a `<style>` tag because image paths are also normalized.

## Useful Methods

| Method                            | Description                                                                                                                                                                                                |
|-----------------------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| disableLogging()                  | Disables email logging - by default it is enabled                                                                                                                                                          |
| disableTwigRendering()            | Uses the subject, html and text exactly as set, without evaluating them as Twig templates - by default the Twig rendering is enabled (`enableTwigRendering()`, `isTwigRenderingEnabled()`) |
| setParams(array)                  | Sets the parameters to the request object and the Twig engine                                                                                                                                             |
| setParam($key, $value)            | Sets a single parameter to the request object and the Twig engine                                                                                                                                         |
| isValidEmailAddress(emailAddress) | Static helper to validate a email address                                                                                                                                                                  |
| setDocument(Document_Email)       | Sets the email document                                                                                                                                                                                    |
| getDocument()                     | Returns the Document                                                                                                                                                                                       |
| getSubjectRendered()              | Renders the content as a Twig template with the provided params and returns the resulting Subject                                                                                                                                |
| getBodyHtmlRendered()             | Renders the content as a Twig template with the content and returns the resulting HTML                                                                                                                                   |
| getBodyTextRendered()             | Renders the content as a Twig template with the content and returns the resulting text if a text was set with `$mail->text()`. If no text was set, a text version on the html email will be automatically created |

## Usage Example

```php
$params = ['firstName' => 'Pim', 'lastName' => 'Core', 'product' => 73613];

//sending an email document (pimcore document)
$mail = new \Pimcore\Mail();
$mail->to('example@pimcore.org');
$mail->setDocument('/email/myemaildocument');
$mail->setParams($params);
$mail->send();


// sending a text-mail

$mail = new \Pimcore\Mail();
$mail->to('example@pimcore.org');
$mail->text("This is just plain text");
$mail->send();

// Sending a rich text (HTML) email with Twig expressions
$mail = new \Pimcore\Mail();
$mail->to('example@pimcore.org');
$mail->bcc("bcc@pimcore.org");
$mail->setParams([
    'myParam' => 'Just a simple text'
]);
$mail->html("<b>some</b> rich text: {{ myParam }}");
$mail->send();

//adding an asset as attachment
if($asset instanceof Asset) {
   $mail->attach($asset->getData(), $asset->getFilename(), $asset->getMimeType());
}

//Embedding Images
$mail = new \Pimcore\Mail();
$mail->to('example@pimcore.org');

$mail->embed($asset->getData(), 'logo', $asset->getMimeType());
//or
$mail->embedFromPath($asset->getRealFullPath(), 'logo', $asset->getMimeType());

$mail->html("Embedded Image: <img src='cid:logo'>"); //image name(passed second argument in embed) as ref
$mail->send();
```

## Twig Rendering and Untrusted Input

The subject, the html and the text body set on `Pimcore\Mail`, as well as the rendered Email document, are
evaluated as Twig templates (in the [Twig sandbox](../03_Security_and_Authentication/07_Twig_Sandbox_Object_Access.md)) with
the params set via `setParams()`/`setParam()`. Therefore:

- Never concatenate untrusted input (e.g. form data) into the subject or the body. Pass it as a param and use a
  placeholder such as `{{ myParam }}` instead.
- When rendering an Email document, the `{` character in string params (also in nested arrays) is replaced by an
  internal placeholder for the document template, so that printed values cannot form Twig syntax; it is turned back
  into `{` after the rendered content was evaluated. Template logic that compares or measures such values sees the
  placeholder. Values printed through getters of object params are not changed; pass untrusted data as plain string
  params.
- If the content is already rendered or contains data that must be sent as it is, call `disableTwigRendering()`.
  The subject, html and text are then used exactly as set; CSS embedding, URL normalization and the generated text
  part still apply.

```php
$mail = new \Pimcore\Mail();
$mail->to('example@pimcore.org');
$mail->subject($alreadyRenderedSubject);
$mail->html($alreadyRenderedHtml);
$mail->disableTwigRendering();
$mail->send();
```
