<?php

namespace ApiMedia\Documentation;

enum DocumentationNodeType: string
{
    case Guide = 'guide';
    case Section = 'section';
    case Chapter = 'chapter';
}
