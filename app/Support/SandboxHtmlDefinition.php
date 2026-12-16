<?php

namespace App\Support;

use HTMLPurifier_HTMLDefinition;
use Stevebauman\Purify\Definitions\Html5Definition;

class SandboxHtmlDefinition extends Html5Definition
{
    public static function apply(HTMLPurifier_HTMLDefinition $definition)
    {
        parent::apply($definition);

        // TipTap CommentMark extension uses data-thread-id on spans
        $definition->addAttribute('span', 'data-thread-id', 'Text');

        // TipTap Highlight/Mark extension uses data-color on mark
        $definition->addAttribute('mark', 'data-color', 'Text');

        // TipTap Footnote extension keeps the note itself on the marker,
        // so the text travels with the paragraph it belongs to
        $definition->addAttribute('sup', 'data-footnote', 'Text');
        $definition->addAttribute('sup', 'data-footnote-index', 'Text');

        //  mentions from the MentionEditor (span) and the full editor (a)
        $definition->addAttribute('span', 'data-username', 'Text');
        $definition->addAttribute('span', 'data-user-id', 'Text');
        $definition->addAttribute('a', 'data-username', 'Text');
    }
}
