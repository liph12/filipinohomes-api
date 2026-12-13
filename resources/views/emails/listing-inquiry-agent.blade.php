{{-- Listing inquiry, AGENT's copy: sent (BCC behind info@) once the inquiry is approved and assigned.
     Deliberately holds nothing of the client (no name, email, number or message): the agent opens the inquiry in their
     account to read it, and what the client wrote stays there. $message and the sender fields are still passed to the
     view and are not shown.
     Built from the shared email components (resources/views/components/email). --}}
<x-email.layout footer="You're receiving this because you're the listing owner.">
    <x-email.heading color="green">New inquiry on your listing</x-email.heading>

    <x-email.greeting :name="ucwords(strtolower($greetingName))">
        You have received an inquiry from a client on the listing you posted.
    </x-email.greeting>

    <x-email.listing-card :listing="$listing" label="Your Listing" />

    {{-- Replies go through the website (Reply-To is a no-reply address). No "View Listing" button: this is about the inquiry. --}}
    <x-email.respond
        :url="$frontendUrl.'/inbox/'.$slug"
        button="View inquiry"
        :new-tab="true"
        title="Open the inquiry in your Filipino Homes account to read it and reply."
        note="Please reply within 24 hours." />
</x-email.layout>
