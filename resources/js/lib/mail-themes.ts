import type { MailBackground, Preferences } from './mail';

export const mailThemes: {
    value: Preferences['palette'];
    name: string;
    description: string;
}[] = [
    {
        value: 'default',
        name: 'WebMail',
        description: 'Clear blue, familiar and focused.',
    },
    {
        value: 'ocean',
        name: 'Ocean',
        description: 'Cool teal with a little breathing room.',
    },
    {
        value: 'forest',
        name: 'Forest',
        description: 'Soft greens for a calmer inbox.',
    },
    {
        value: 'terracotta',
        name: 'Terracotta',
        description: 'Warm clay and paper tones.',
    },
    {
        value: 'plum',
        name: 'Plum',
        description: 'Muted violet with a gentle contrast.',
    },
    {
        value: 'graphite',
        name: 'Graphite',
        description: 'Quiet neutrals, down to the details.',
    },
];

export const photoThemes: {
    value: Exclude<MailBackground, 'none' | 'custom'>;
    name: string;
    credit: string;
}[] = [
    { value: 'lake', name: 'Mountain lake', credit: 'Bonnie Moreland, CC0' },
    { value: 'forest', name: 'Misty pines', credit: 'Jon Flobrant, CC0' },
    { value: 'coast', name: 'Coast', credit: 'James St. John, CC BY 2.0' },
    {
        value: 'dunes',
        name: 'Night dunes',
        credit: 'NPS / Patrick Myers, public domain',
    },
    {
        value: 'leaves',
        name: 'Autumn',
        credit: 'U.S. Forest Service, public domain',
    },
    { value: 'clouds', name: 'Clouds', credit: 'Free Nature Stock, CC0' },
    { value: 'peaks', name: 'Snow peaks', credit: 'Ali Sabbagh, CC0' },
    { value: 'meadow', name: 'Meadow', credit: 'Gerda Arendt, CC0' },
];
export const photoThemeImage = (value: string, size: 'full' | 'thumb') =>
    `/themes/${value}${size === 'thumb' ? '-thumb' : ''}.webp`;
