<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;
use App\Support\OperatorRole;

/**
 * Extends CrmPolicy so the generic CRM screens keep their existing abilities
 * while the WhatsApp inbox adds scoped, role-aware ones.
 */
class WhatsAppOperatorPolicy extends CrmPolicy
{
    public function viewInbox(User $user): bool
    {
        return OperatorRole::isOperator($user);
    }

    /**
     * The inbox list and the messages are scoped by the instance the user can
     * access. The policy only checks that the user is an active operator.
     */
    public function viewConversation(User $user, Contact $contact): bool
    {
        return OperatorRole::isOperator($user);
    }

    public function sendMessage(User $user, Contact $contact): bool
    {
        return $this->viewConversation($user, $contact);
    }

    /**
     * Attending a conversation is scoped by instance in the controllers. Any
     * active operator may assume a conversation of a number they manage.
     */
    public function assign(User $user, Contact $contact): bool
    {
        return OperatorRole::isOperator($user);
    }

    public function viewHistory(User $user): bool
    {
        return OperatorRole::isOperator($user);
    }
}
