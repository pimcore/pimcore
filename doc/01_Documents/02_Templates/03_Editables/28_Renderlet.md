---
title: Renderlet
description: Multipurpose container for rendering any Pimcore element (document, asset, object) via a custom controller action.
---

# Renderlet Editable

## General

The renderlet is a special container which is able to handle every element in Pimcore (Documents, Assets, Objects).
You can decide in your controller/action what to do with the element which is linked to the renderlet.
So it's possible to make a multifunctional area in editmode where the editor can drop anything on it.
A typical use-case would be to render product objects within a document. 

## Configuration

| Name           | Type      | Description                                                                        | Mandatory   |
|----------------|-----------|------------------------------------------------------------------------------------|-------------|
| `controller`   | string    | Specify controller reference, e.g. `App\Controller\FooController::myAction`  | X           |
| `template`     | string    | Specify template                                                                   |             |
| `className`    | string or string[] | Specify class name (if type **object** chosen) as single string or as string array |    |
| `height`       | integer or string   | Height of the renderlet in pixel or 'auto'                               |             |
| `reload`       | bool      | Reload document on change                                                          |             |
| `title`        | string    | Add a title to the box in editmode                                                 |             |
| `type`         | string    | The type of the element assigned to the renderlet (document,asset,object)          |             |
| `width`        | integer   | Width of the renderlet in pixel                                                    |             |
| `class`        | string    | A CSS class that is added to the surrounding container of this element in editmode |             |

Optionally you can pass every parameter (with a scalar data type) you like to the renderlet which can be accessed in 
the configured controller with `$request->query->get('yourKey')`. Values in `query` are always strings.

## Methods

| Name            | Return    | Description                                                 |
|-----------------|-----------|-------------------------------------------------------------|
| `isEmpty()`     | bool      | Whether the editable is empty or not.                       |

## In the configured Controller Action

One rule applies to the parameters of the controller: **everything Pimcore provides is passed as request `attributes`, 
everything you configure yourself is passed as `query` parameters.**

| Parameter                                                     | Where                          | Description                                                                                      |
|---------------------------------------------------------------|--------------------------------|--------------------------------------------------------------------------------------------------|
| `id`                                                          | `$request->attributes`         | The id of the element assigned to the renderlet (integer)                                        |
| `type`                                                        | `$request->attributes`         | The type of the element assigned to the renderlet (document, asset, object)                      |
| `subtype`                                                     | `$request->attributes`         | The subtype of the element assigned to the renderlet (folder, image, link, page, classname, ...) |
| `template`, `width`, `height`, `title`, `reload`, `className`, `class` | `$request->attributes` | The configuration of the editable, as far as it was configured                          |
| `contentDocument`, `_locale`, `_template`                     | `$request->attributes`         | The document the renderlet is placed on, its locale and its template                             |
| your own parameters                                           | `$request->query`              | Every parameter you configured on top of it, the values are strings                              |

> The `type` configuration option (the allowed element types) is not passed to the controller. The `type` attribute is 
> always the type of the assigned element.

> Until Pimcore 2027.1 `id`, `type` and `subtype` are also available in `$request->query`, and your own parameters in 
> `$request->attributes` (which triggers a deprecation). Both are deprecated and are removed in Pimcore 2027.1.

## Example

The code below shows how to use renderlet to create gallery based on it. 

### Specify the Renderlet Editable in a Template

```twig
<section id="renderlet-gallery">
    {{
        pimcore_renderlet("myGallery", {
            "controller": "App\\Controller\\ContentController::myGalleryAction",
            "title": "Drag an asset folder here to get a gallery",
            "height": 400
        })
    }}
</section>
```

Now editors are able to put elements onto the renderlet in the editmode.

<div class="image-as-lightbox"></div>

![Renderlet gallery - editmode](../../../img/editables_renderlet_gallery_example_editmode.png)

### Specify the Controller Action

```php
#[Template('content/my_gallery.html.twig')]
public function myGalleryAction(Request $request): array
{
    if ('asset' === $request->attributes->get('type')) {
        $asset = Asset::getById($request->attributes->getInt('id'));
        if ('folder' === $asset->getType()) {
            return [
                'assets' => $asset->getChildren()
            ];
        }
    }

    return [];
}
```

The action is responsible for validation and transferring assets to the view.
Of course, to limit access to the renderlet, you can use the `type` configuration option as well. 

### Create View

Now you have to create the template file at: `templates/content/my_gallery.html.twig`

```twig
{% if assets %}
    <div class="area-gallery-single-images row">
        {% for asset in assets %}
            {% if asset is instanceof('\\Pimcore\\Model\\Asset\\Image') %}
                <div class="col-md-4">
                    <div class="pimcore_block_entry">
                        {{ asset.getThumbnail("galleryThumbnail").getHTML()|raw }}
                    </div>
                </div>
            {% endif %}
        {% endfor %}
    </div>
{% endif %}
```

And the final view is like, below:

<div class="image-as-lightbox"></div>

![Rendered renderlet - frontend](../../../img/editables_renderlet_rendered_view.png)


## Editmode

> Please be aware, that the renderlet itself is not editmode-aware. If you need to determine within the renderlet whether in editmode or not, you need to pass that parameter to the renderlet.

```twig
{{
	pimcore_renderlet("myRenderlet", {
		....
		"editmode": editmode
	})
}}
```

Within the renderlet, you can access the editmode parameter as follows:

```twig
{% if editmode %}
```
