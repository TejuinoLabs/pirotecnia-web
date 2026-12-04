export const browserVoiceCapture = () => ({ recording:false, recorder:null, stream:null, audio:null, audioUrl:"",
    async record() {
        try {
            if (this.recording) { this.recorder.stop(); this.recording = false; return; }
            this.clearAudio();
            this.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const chunks = [];
            this.recorder = new MediaRecorder(this.stream);
            this.recorder.ondataavailable = e => chunks.push(e.data);
            this.recorder.onstop = () => {
                this.audio = new File(chunks, 'nota.webm', { type: this.recorder.mimeType });
                this.audioUrl = URL.createObjectURL(this.audio);
                this.stream.getTracks().forEach(t => t.stop());
            };
            this.recorder.start(); this.recording = true;
            setTimeout(() => { if (this.recording) { this.recorder.stop(); this.recording = false; } }, 120000);
        } catch (_) { this.error = 'No se pudo acceder al micrófono. Revisa los permisos o adjunta una nota de voz.'; }
    },
    clearAudio() { if (this.audioUrl) URL.revokeObjectURL(this.audioUrl); this.audio = null; this.audioUrl = ''; },
    destroy() { this.stream?.getTracks().forEach(t => t.stop()); this.clearAudio(); },
});
