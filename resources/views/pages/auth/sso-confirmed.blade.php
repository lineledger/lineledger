<x-layouts::auth :title="__('Confirmed')">
    <div class="flex flex-col gap-6" data-test="sso-confirmed">
        <x-auth-header
            :title="__('Thanks, it\'s you')"
            :description="__('Close this tab and finish what you were doing in the other one. This confirmation lasts 5 minutes.')"
        />
    </div>
</x-layouts::auth>
