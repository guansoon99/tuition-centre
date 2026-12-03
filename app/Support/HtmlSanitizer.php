<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitizes user-submitted HTML from the rich-text editor before it goes
 * into the database. Only a small whitelist of tags + attributes is kept;
 * everything else (script tags, inline event handlers, javascript: URLs,
 * etc.) is stripped.
 */
class HtmlSanitizer
{
    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        static $purifier = null;

        if ($purifier === null) {
            $config = HTMLPurifier_Config::createDefault();
            // Quill output tags + a couple of extras the editor emits.
            // class= is kept on block elements so Quill's alignment classes
            // (ql-align-center/right/justify) survive — see Attr.AllowedClasses
            // below for the whitelist.
            $config->set(
                'HTML.Allowed',
                'p[class],br,strong[style],em[style],u[style],s[style],h1[class],h2[class],h3[class],ul,ol,li[class],a[href|target|rel|style],img[src|alt|width|height|style],blockquote[class],code[style],pre,hr,'
                .'table,thead,tbody,tfoot,tr,th[colspan|rowspan],td[colspan|rowspan],colgroup,col,'
                .'video[src|controls|width|height|preload|poster],source[src|type],'
                // Quill emits colour/highlight as an inline style, but NOT always
                // on a <span>: when the text already carries an inline format it
                // puts the style on that element instead, so bold red text is
                // <strong style="color:...">, never <span><strong>. Every inline
                // tag Quill can attach a style to therefore needs [style], or the
                // colour is silently stripped on save while the bold survives.
                // Block formats (headings, lists, blockquotes) still wrap in a
                // span. CSS.AllowedProperties below limits the properties to
                // colour and background-colour, so [style] cannot smuggle
                // anything else in.
                .'span[style]'
            );
            $config->set('Attr.AllowedClasses', [
                'ql-align-center',
                'ql-align-right',
                'ql-align-justify',
            ]);
            // height is for images: a height the teacher typed at upload is an
            // inline style, the only thing that beats the page's height:auto.
            $config->set('CSS.AllowedProperties', ['color', 'background-color', 'height']);
            // An image's width/height are the size the teacher picked at
            // upload. The default cap (1200) would shrink one side of a large
            // custom size and not the other, stretching the picture.
            $config->set('HTML.MaxImgLength', null);
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'data' => true]);
            $config->set('HTML.TargetBlank', true);
            $config->set('AutoFormat.RemoveEmpty', true);
            // RemoveEmpty judges by inner content, and a <video src> has none,
            // so it deleted every uploaded lesson video on save. The predicate
            // is the exemption list; these are HTMLPurifier's defaults plus
            // video/source, kept as long as they point at something.
            $config->set('AutoFormat.RemoveEmpty.Predicate', [
                'colgroup' => [], 'th' => [], 'td' => [], 'iframe' => ['src'],
                'video' => ['src'], 'source' => ['src'],
            ]);
            // Don't cache to disk — keeps the local-dev experience portable.
            $config->set('Cache.DefinitionImpl', null);

            // HTMLPurifier defaults to HTML 4 which doesn't know about <video>
            // and <source>. Register them manually so the whitelist above is
            // actually recognized. Bumping DefinitionRev when this changes
            // invalidates any in-memory cache from an earlier request.
            $config->set('HTML.DefinitionID', 'tuition-html5-media');
            $config->set('HTML.DefinitionRev', 3);
            if ($def = $config->maybeGetRawHTMLDefinition()) {
                $def->addElement('video', 'Block', 'Optional: (source, Flow) | (Flow)', 'Common', [
                    'src' => 'URI',
                    'controls' => 'Bool',
                    'width' => 'Length',
                    'height' => 'Length',
                    'preload' => 'Enum#auto,metadata,none',
                    'poster' => 'URI',
                ]);
                $def->addElement('source', 'Block', 'Empty', 'Common', [
                    'src' => 'URI',
                    'type' => 'Text',
                ]);
            }

            $purifier = new HTMLPurifier($config);
        }

        return CourseMedia::relativeUrls($purifier->purify($html));
    }
}
