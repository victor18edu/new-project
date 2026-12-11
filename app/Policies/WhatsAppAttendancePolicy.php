<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WhatsAppAttendance;
use App\Support\OperatorRole;

class WhatsAppAttendancePolicy
{
    public function view(User $user, WhatsAppAttendance $attendance): bool
    {
        if (OperatorRole::canViewAllConversations($user)) {
            return true;
        }

        if ($attendance->operator_id === $user->id) {
            return true;
        }

        return $attendance->whatsapp_instance_id !== null
            && $attendance->instance?->owner_id === $user->id;
    }

    public function close(User $user, WhatsAppAttendance $attendance): bool
    {
        if (in_array($attendance->status, [WhatsAppAttendance::STATUS_CLOSED, WhatsAppAttendance::STATUS_TRANSFERRED], true)) {
            return false;
        }

        if (OperatorRole::isManager($user)) {
            return true;
        }

        return $attendance->status === WhatsAppAttendance::STATUS_OPEN
            && $attendance->operator_id === $user->id;
    }
}
