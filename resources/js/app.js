import "./bootstrap";
import "./inventory-panel";
import "./intelligent-inventory";
import {
    Livewire,
    Alpine,
} from "../../vendor/livewire/livewire/dist/livewire.esm";

Livewire.start();

window.Livewire = Livewire;
