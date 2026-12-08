/**
 * Choix des coordonnées d'une localité : clic ou déplacement du repère sur une carte,
 * ou position actuelle de l'appareil. Les valeurs vont dans les propriétés Livewire latitude / longitude.
 * Leaflet est chargé à la demande.
 */
export const pinIcon = (L) => L.divIcon({
    className: '',
    html: '<span style="display:block;width:18px;height:18px;border-radius:9999px;background:#1d3d6f;border:3px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.45)"></span>',
    iconSize: [18, 18],
    iconAnchor: [9, 9],
});

export default ($wire, center = [7.54, -5.55], zoom = 6) => ({
    locating: false,
    error: null,

    async init() {
        const L = (await import('leaflet')).default;
        await import('leaflet/dist/leaflet.css');
        this.L = L;

        this.map = L.map(this.$refs.map).setView(center, zoom);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19, attribution: '&copy; contributeurs OpenStreetMap',
        }).addTo(this.map);

        this.map.on('click', (event) => this.set(event.latlng.lat, event.latlng.lng, false));
        this.sync();

        // Coordonnées saisies à la main : le repère suit.
        $wire.$watch('latitude', () => this.sync());
        $wire.$watch('longitude', () => this.sync());

        // La carte est dans une fenêtre : sa taille n'est connue qu'une fois affichée.
        new ResizeObserver(() => this.map.invalidateSize()).observe(this.$refs.map);
    },

    current() {
        const lat = parseFloat(String($wire.latitude).replace(',', '.'));
        const lng = parseFloat(String($wire.longitude).replace(',', '.'));

        return Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? [lat, lng] : null;
    },

    sync() {
        const position = this.current();
        if (! position) {
            if (this.marker) {
                this.map.removeLayer(this.marker);
                this.marker = null;
            }

            return;
        }
        if (! this.marker) {
            this.marker = this.L.marker(position, { draggable: true, icon: pinIcon(this.L) }).addTo(this.map);
            this.marker.on('dragend', () => {
                const { lat, lng } = this.marker.getLatLng();
                this.set(lat, lng, false);
            });
        } else {
            this.marker.setLatLng(position);
        }
        // Localité modifiée ou coordonnées saisies hors du cadre : la carte s'y recentre.
        if (! this.map.getBounds().contains(position)) {
            this.map.setView(position, 13);
        }
    },

    set(lat, lng, center = true) {
        $wire.latitude = lat.toFixed(6);
        $wire.longitude = lng.toFixed(6);
        this.sync();
        if (center) this.map.setView([lat, lng], Math.max(this.map.getZoom(), 14));
    },

    locate() {
        if (! navigator.geolocation) {
            this.error = 'La géolocalisation n’est pas disponible sur cet appareil.';

            return;
        }
        this.locating = true;
        this.error = null;
        navigator.geolocation.getCurrentPosition(
            (position) => {
                this.locating = false;
                this.set(position.coords.latitude, position.coords.longitude);
            },
            (error) => {
                this.locating = false;
                this.error = error.code === error.PERMISSION_DENIED
                    ? 'Accès à la position refusé : autorisez-le dans le navigateur, ou cliquez sur la carte.'
                    : 'Position introuvable : cliquez sur la carte pour placer la localité.';
            },
            { enableHighAccuracy: true, timeout: 15000 },
        );
    },
});
