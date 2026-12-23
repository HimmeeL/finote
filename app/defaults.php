<?php
/** Default categories every new user starts with: [name, type, tabler icon, palette key]. */
if (!defined('FINOTE_DEFAULT_CATEGORIES')) {
    define('FINOTE_DEFAULT_CATEGORIES', [
        ['Salary', 'income', 'briefcase', 'green'],
        ['Bonus', 'income', 'award', 'teal'],
        ['Freelance', 'income', 'device-laptop', 'lime'],
        ['Gift', 'income', 'gift', 'pink'],
        ['Investment return', 'income', 'trending-up', 'violet'],
        ['Other income', 'income', 'coin', 'slate'],
        ['Food & drinks', 'expense', 'tools-kitchen-2', 'orange'],
        ['Transport', 'expense', 'bus', 'blue'],
        ['Shopping', 'expense', 'shopping-bag', 'pink'],
        ['Bills & utilities', 'expense', 'bolt', 'amber'],
        ['Housing', 'expense', 'home', 'brown'],
        ['Health', 'expense', 'heart-rate-monitor', 'rose'],
        ['Education', 'expense', 'school', 'violet'],
        ['Entertainment', 'expense', 'movie', 'teal'],
        ['Family', 'expense', 'users', 'green'],
        ['Fees & charges', 'expense', 'receipt-tax', 'slate'],
        ['Other expense', 'expense', 'dots', 'slate'],
    ]);
}
