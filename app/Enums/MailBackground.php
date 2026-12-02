<?php

namespace App\Enums;

enum MailBackground: string
{
    case None = 'none';
    case Lake = 'lake';
    case Forest = 'forest';
    case Coast = 'coast';
    case Dunes = 'dunes';
    case Leaves = 'leaves';
    case Clouds = 'clouds';
    case Peaks = 'peaks';
    case Meadow = 'meadow';
    case Custom = 'custom';
}
