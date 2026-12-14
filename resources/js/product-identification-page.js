import {posScanner} from './pos-scanner.js';
window.productIdentification = () => ({
    ...posScanner(), base: '/inventory/operations/cashier',
    prefs: {sound: false, haptic: false}, largeText: false,
    preference() {}, closeDialog(name) { this.$refs[name]?.close(); },
    destroy() { this.destroyScanner(); this.identificationAudio?.close(); },
});
