---
title: "Dynamic Text Labels"
description: "Generating layout text dynamically based on object data and label context."
---

# Dynamic Text Labels

Similar to the [CalculatedValue](../01_Data_Types/10_Calculated_Value_Type.md) data type,
generate the Layout Text dynamically based on the current object and the label's context. Two options exist for defining dynamic content: 
- Providing a custom renderer class
- Using twig in template
This is an alternative to the static text defined in the class definition.

The preview tab shows a preview of the generated content. If your content uses object context, drag and drop an object onto the "Drag Object for Preview" field to check the output in the preview tab.

:::info Rendering only
Dynamic Text Labels are rendered on the fly whenever the object editor is displayed.
The generated text is never saved to the database or anywhere else and is not part of
the object's data. If you need a computed value that is persisted, queryable, and
exportable, use a [Calculated Value](../01_Data_Types/10_Calculated_Value_Type.md) instead.
:::

## Custom Renderer Class

Consider the following example.

It uses a custom renderer service implementing `DynamicTextLabelInterface` that returns a dynamic text string from the `renderLayoutText` method, with additional data passed to the rendering method.

![Class Definition](../../../img/dynamic_textlabel_1.png)

Here is an example for a rendering class.

```php
<?php

namespace App\Helpers;

use Pimcore\Model\DataObject\ClassDefinition\Layout\DynamicTextLabelInterface;
use Pimcore\Model\DataObject\Concrete;

class CustomRenderer implements DynamicTextLabelInterface
{
    /**
     * @param string $data as provided in the class definition
     */
    public function renderLayoutText(string $data, ?Concrete $object, array $params): string
    {
        $text = '<h1 style="color: #F00;">Last reload: ' . date('c') . '</h1>' .
            '<h2>Additional Data: ' . htmlspecialchars($data) . '</h2>';

        if ($object) {
            $text .= '<h3>BTW, my fullpath is: ' . htmlspecialchars($object->getFullPath()) . ' and my ID is ' . $object->getId() . '</h3>';
        }

        return $text;
    }
}
```

The returned string is used as final HTML. It is **not** evaluated as a Twig template, so escape all element data
(keys, paths, field values) and the additional data before adding it to the output, as shown above. If a renderer
needs Twig, it has to render its own trusted template and pass element data only as template variables.

*$data* will contain the additional data from the class definition. In *$params* you will find additional information about the current context.
For example: If the text label lives inside a field collection, *$params* will contain the name of the field collection (and the name of the label itself).

The result will be as follows:

![Editmode](../../../img/dynamic_textlabel_2.png)

## Twig & Preview
Use Twig syntax inside the HTML editor (Source Edit). Twig is only evaluated in the static text of the class
definition, not in the output of a Renderer class. You can also check the generated output in preview tab.

Following variables are available in twig context: 
- `object` - current data object
- `data` - data provided to renderer defined in the class definition

Here is an example of Twig content in htmleditor source edit mode:

![Template Class Definition](../../../img/dynamic_textlabel_3.png)

![Template editmode](../../../img/dynamic_textlabel_4.png)

### Sandbox Restrictions
Dynamic Text renders user-controlled Twig templates in a sandbox with restrictive
security policies for tags, filters, and functions. Use the following configuration to allow more in template rendering:

```yaml
    pimcore:
          templating_engine:
              twig:
                sandbox_security_policy:
                  tags: ['if']
                  filters: ['upper']
                  functions: ['include', 'path']
```

The `functions` list is the complete list of callable functions: `pimcore_*` functions are not allowed
by default, and some of them (e.g. `pimcore_object`, `pimcore_asset`, `pimcore_user`) cannot be enabled at all.
The sandbox also restricts which objects a template may call methods or access properties
on. See [Twig Sandbox Object Access](../../../09_Development_Tools/03_Security_and_Authentication/07_Twig_Sandbox_Object_Access.md)
for the `blocked_classes` / `allowed_classes` options.
