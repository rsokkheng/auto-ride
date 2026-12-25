<?php

/*
 * Words masked with *** in chat messages and rating comments (App Store
 * Guideline 1.2: filter objectionable content). Matched as whole words,
 * case-insensitive. Add Khmer or Chinese terms in MODERATION_EXTRA_WORDS
 * (comma-separated) without a code change.
 */
return [
    'blocked_words' => array_values(array_filter(array_merge([
        'fuck', 'fucking', 'fucker', 'motherfucker', 'shit', 'bullshit', 'bitch', 'bastard',
        'asshole', 'dick', 'cunt', 'pussy', 'whore', 'slut', 'nigger', 'nigga', 'faggot',
        'retard', 'wanker', 'twat',
    ], array_map('trim', explode(',', (string) env('MODERATION_EXTRA_WORDS', '')))))),
];
