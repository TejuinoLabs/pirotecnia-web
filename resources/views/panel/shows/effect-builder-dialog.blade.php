<dialog x-ref="builderDialog" class="eb-dialog" aria-label="Constructor de efectos" @close="resumeBuilderPlayback()" @cancel="window.dispatchEvent(new Event('effect-builder-close'))">
    @include('panel.shows.effect-builder', ['embedded' => true])
</dialog>
