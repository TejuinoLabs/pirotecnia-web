// Page-local editor state. Drafts (including files) are saved on the server before navigation.
window.websiteEditor = (options) => ({
    dirty: Boolean(options.recover), approved: Boolean(options.approved), hasRecord: Boolean(options.hasRecord), submitting: false, leaving: null, needsRights: false,
    init() {
        const navigation = this.$root.querySelector('[data-section-navigation]');
        this._media=matchMedia('(min-width: 1200px)');
        this._resizeNavigation=event=>{navigation.open=event.matches;};
        navigation.open=this._media.matches;
        this._media.addEventListener('change',this._resizeNavigation);
        this.updateRights();
        this.$root.addEventListener('click', event => {
            const link = event.target.closest('[data-editor-navigation]');
            if (link && this.dirty) {
                event.preventDefault(); this.leaving = link.href; this.$refs.leaveDialog.showModal();
            }
            const error = event.target.closest('[data-error-link]');
            if (error) {
                event.preventDefault();
                const target = document.getElementById(error.hash.slice(1));
                for (let parent=target?.parentElement; parent; parent=parent.parentElement) if (parent.tagName==='DETAILS') parent.open=true;
                target?.focus(); target?.scrollIntoView({block:'center'});
            }
        });
        this.$root.addEventListener('focusin', event => {
            if (!event.target.closest('#website-editor,.wc-sidebar')) return;
            const bar = this.$refs.actions.getBoundingClientRect();
            if (event.target.getBoundingClientRect().bottom > bar.top-16) event.target.scrollIntoView({block:'center'});
        });
        this.$root.addEventListener('keydown',event=>{
            if(event.key!=='Escape')return;
            if(this.$refs.leaveDialog.open)return;
            const openMenu=this.$root.querySelector('.wc-more[open]');
            if(openMenu){openMenu.open=false;openMenu.querySelector('summary').focus();}
            else if(navigation.open&&!this._media.matches){navigation.open=false;navigation.querySelector('summary').focus();}
        });
        this._unload = event => { if(this.dirty&&!this.submitting){event.preventDefault();event.returnValue='';} };
        window.addEventListener('beforeunload',this._unload);
        this._placeActions=()=>{
            cancelAnimationFrame(this._measureFrame);
            this._measureFrame=requestAnimationFrame(()=>{
                const rect=this.$root.querySelector('.wc-content').getBoundingClientRect();
                this.$refs.actions.style.left=`${rect.left}px`;
                this.$refs.actions.style.right=`${innerWidth-rect.right}px`;
                this.$root.style.setProperty('--wc-action-height',`${this.$refs.actions.offsetHeight}px`);
            });
        };
        this._observer = new ResizeObserver(this._placeActions);
        this._observer.observe(this.$refs.actions);
        this._observer.observe(this.$root.querySelector('.wc-content'));
        const shell=this.$root.closest('.shell-main');if(shell)this._observer.observe(shell);
        if(options.hasErrors) this.$nextTick(()=>this.$root.querySelector('[data-error-summary]')?.focus());
    },
    destroy(){window.removeEventListener('beforeunload',this._unload);this._observer?.disconnect();this._media?.removeEventListener('change',this._resizeNavigation);cancelAnimationFrame(this._measureFrame);},
    changed(event){
        if(!event.target.closest('#website-editor'))return;
        this.dirty=true; this.updateRights();
    },
    prepareSubmission(event){
        // Keep the explicit action even when loading feedback disables its button.
        this.$refs.navigationAction.disabled=false;
        this.$refs.navigationAction.value=event.submitter?.value||'draft';
        if(!this.leaving){this.$refs.returnSection.value='';this.$refs.returnEdit.value='';}
        this.submitting=true;
    },
    updateRights(){
        const previous=this.needsRights;
        const form=this.$root.querySelector('#website-editor');
        const file=form.querySelector('[name=media]');
        this.needsRights=['events','testimonials','legal','claims','collaborators','social','community'].includes(options.section)||Boolean(file?.files.length)||Boolean(form.querySelector('.wc-media-preview')&&!form.querySelector('[name=remove_media]')?.checked);
        if(!previous&&this.needsRights){const panel=this.$root.querySelector('.wc-evidence');if(panel)panel.open=true;}
    },
    saveAndLeave(){
        if(!this.leaving)return;
        const destination=new URL(this.leaving);
        this.$refs.returnSection.value=destination.searchParams.get('section')||'general';
        this.$refs.returnEdit.value=destination.searchParams.get('edit')||'';
        this.$refs.navigationAction.disabled=false;
        this.submitting=true;
        this.$root.querySelector('#website-editor').requestSubmit();
    },
    discardAndLeave(){const destination=this.leaving;this.dirty=false;this.$refs.leaveDialog.close();if(destination)location.assign(destination);},
});
