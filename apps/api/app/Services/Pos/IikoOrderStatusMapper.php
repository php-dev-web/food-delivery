<?php

namespace App\Services\Pos;

class IikoOrderStatusMapper
{
    public function toLocal(?string $status): ?string
    {
        return match (strtolower((string) $status)) {
            'new', 'waitcooking', 'pending', 'awaitingconfirmation' => 'accepted',
            'cookingstarted', 'cooking', 'confirmed' => 'cooking',
            'cookingcompleted', 'waiting', 'ready' => 'ready',
            'onway', 'delivery' => 'delivering',
            'delivered', 'closed' => 'completed',
            'cancelled', 'canceled', 'rejected' => 'cancelled',
            default => null,
        };
    }

    public function canAdvance(string $current, string $next): bool
    {
        $rank = ['new' => 0, 'accepted' => 1, 'cooking' => 2, 'ready' => 3, 'delivering' => 4, 'completed' => 5];
        if ($next === 'cancelled') {
            return !in_array($current, ['completed', 'cancelled'], true);
        }
        if ($current === 'cancelled') {
            return false;
        }

        return ($rank[$next] ?? -1) > ($rank[$current] ?? -1);
    }
}
