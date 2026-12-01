<?php

namespace App\Http\Controllers\Web;

use App\Actions\SendWhatsAppMessage;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\SendWhatsAppMessageRequest;
use App\Models\Contact;
use App\Models\WhatsAppInstance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class WhatsAppController extends Controller
{
    public function show(Contact $contact): View
    {
        Gate::authorize('viewInbox', Contact::class);
        Gate::authorize('viewConversation', $contact);

        $messages = $contact->whatsappMessages()
            ->with(['sender:id,name', 'editor:id,name', 'instance:id,name,label'])
            ->latest('created_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        // Paginate newest first, then display oldest first so the latest message
        // sits at the bottom of the conversation.
        $messages->setCollection($messages->getCollection()->reverse()->values());

        $instances = WhatsAppInstance::query()->where('is_active', true)->orderBy('label')->get(['id', 'name', 'label']);
        $defaultInstanceId = $contact->whatsappMessages()
            ->whereNotNull('whatsapp_instance_id')
            ->latest('id')
            ->value('whatsapp_instance_id');

        return view('whatsapp.thread', [
            'contact' => $contact,
            'messages' => $messages,
            'instances' => $instances,
            'defaultInstanceId' => $defaultInstanceId ?: ($instances->first()?->id),
            'currentAttendance' => $contact->whatsappAttendances()
                ->with('operator:id,name')
                ->open()
                ->first(),
        ]);
    }

    public function store(
        SendWhatsAppMessageRequest $request,
        Contact $contact,
        SendWhatsAppMessage $action
    ): RedirectResponse {
        Gate::authorize('sendMessage', $contact);

        $instanceId = $request->validated('whatsapp_instance_id');
        $instance = $instanceId ? WhatsAppInstance::query()->whereKey($instanceId)->where('is_active', true)->first() : null;
        $action->handle($contact, $request->validated()['body'], $request->user(), $instance);

        return redirect()->route('web.contacts.whatsapp.show', $contact)
            ->with('status', 'Mensagem enfileirada para envio.');
    }
}
