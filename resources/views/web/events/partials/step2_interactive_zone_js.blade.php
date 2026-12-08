<script>
    /**
     * =========================================================================
     * CONSTRUCTOR VISUAL DE ZONAS Y BUTACAS VECTORIALES (ESTILO ELEMENTOR + CANVA)
     * Vectorización Real de Píxeles Fiel a la Imagen
     * Eliminación de Vértices Individuales con Selección Verde y Tecla Supr
     * Puntos y Líneas Punteadas Ultra-Finas al Hacer Zoom + Herramienta Escenario
     * =========================================================================
     */
    const SeatMapEditor = {
        zones: [],
        selectedZoneId: null,
        selectedPointIdx: null,
        currentTool: 'select',
        zoom: 1.0,
        pan: { x: 0, y: 0 },
        isPanning: false,
        panStart: { x: 0, y: 0 },
        drawingPoints: [],
        rectStartPoint: null,
        draggingHandle: null,
        isDraggingZone: false,
        dragZoneInfo: null,
        isTransformingGizmo: false,
        gizmoTransformInfo: null,
        isBuyerPreview: false,
        bgOpacity: 0.85,
        viewportWidth: 1000,
        viewportHeight: 650,
        selectedSeatIds: [],
        selectedSeatZoneId: null,
        isMarqueeSelecting: false,
        marqueeStart: null,
        buyerPreviewSelectedSeats: [],

        init: function() {
            this.loadInitialZonesFromDom();
            this.render();
            this.updateImageBadge();
            this.bindGlobalShortcuts();
            this.bindContextMenuDismiss();
        },

        bindContextMenuDismiss: function() {
            document.addEventListener('click', (e) => {
                this.hideContextMenu();
                if (!e.target.closest('#seatContextMenu')) {
                    this.hideSeatContextMenu();
                }
            });
            document.addEventListener('contextmenu', (e) => {
                if (!e.target.closest('.svg-zone-polygon')) {
                    this.hideContextMenu();
                }
                if (!e.target.closest('.svg-seat-item') && !e.target.closest('#seatContextMenu')) {
                    this.hideSeatContextMenu();
                }
            });
        },

        bindGlobalShortcuts: function() {
            window.addEventListener('keydown', (e) => {
                const activeTag = document.activeElement?.tagName;
                const isInput = ['INPUT', 'TEXTAREA', 'SELECT'].includes(activeTag) || document.activeElement?.isContentEditable;
                
                const isDeleteKey = e.key === 'Delete' || e.key === 'Del' || e.code === 'Delete' || 
                                    e.key === 'Backspace' || e.code === 'Backspace' || 
                                    e.keyCode === 46 || e.keyCode === 8;

                if (!isInput && isDeleteKey) {
                    if (this.selectedPointIdx !== null && this.selectedZoneId) {
                        e.preventDefault();
                        e.stopPropagation();
                        this.deleteSelectedPoint();
                        return;
                    }

                    // Solo permitir borrar la zona entera si se presiona Delete/Supr (evitar borrar por error con Backspace)
                    const isPureDelete = e.key === 'Delete' || e.key === 'Del' || e.code === 'Delete' || e.keyCode === 46;
                    if (isPureDelete && this.selectedZoneId) {
                        e.preventDefault();
                        e.stopPropagation();
                        this.deleteSelectedZone();
                    }
                }

                if (this.currentTool === 'polygon' && this.drawingPoints.length > 0) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        this.finishPolygonDrawing();
                    } else if (e.key === 'Escape') {
                        e.preventDefault();
                        this.cancelPolygonDrawing();
                    }
                }
            });
        },

        deleteSelectedPoint: function() {
            const z = this.getSelectedZone();
            if (!z || !Array.isArray(z.points) || this.selectedPointIdx === null) return;

            if (z.points.length <= 3) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Mínimo 3 Vértices',
                        text: 'Un polígono debe tener al menos 3 puntos. Si deseas borrar todo el sector, presiona Supr sin seleccionar un punto.',
                        timer: 2500,
                        showConfirmButton: false,
                        background: '#14141E',
                        color: '#FFFFFF'
                    });
                }
                return;
            }

            z.points.splice(this.selectedPointIdx, 1);
            this.selectedPointIdx = null;
            this.render();
            this.syncToStandardTable();
        },

        loadInitialZonesFromDom: function() {
            const phpInitialZones = @json($eventData['zones'] ?? ($zones ?? []));
            const defaultColors = ['#10B981', '#2563EB', '#38BDF8', '#78350F', '#F59E0B', '#EC4899', '#8B5CF6', '#FF5500'];
            
            let hasInteractiveZones = false;
            this.zones = [];

            if (Array.isArray(phpInitialZones) && phpInitialZones.length > 0) {
                const hasExplicitInteractive = phpInitialZones.some(pz => 
                    pz.is_interactive === true || 
                    pz.is_interactive === 'true' || 
                    pz.is_interactive === 1 || 
                    pz.zone_mode === 'interactive' ||
                    (Array.isArray(pz.points) && pz.points.length >= 3)
                );
                const hasNumberedSeats = phpInitialZones.some(pz => (Array.isArray(pz.seats) && pz.seats.length > 0) || (pz.capacity_type === 'Butacas Numeradas'));

                if (hasExplicitInteractive || hasNumberedSeats) {
                    hasInteractiveZones = true;
                } else {
                    hasInteractiveZones = false;
                }

                phpInitialZones.forEach((pz, idx) => {

                    const yOffset = 70 + (idx * 105);
                    const defaultPoints = [
                        { x: 348, y: yOffset },
                        { x: 652, y: yOffset },
                        { x: 652, y: yOffset + 80 },
                        { x: 348, y: yOffset + 80 }
                    ];

                    let sRows = parseInt(pz.seat_rows || pz.rows) || null;
                    let sCols = parseInt(pz.seat_cols || pz.cols) || null;
                    if ((!sRows || !sCols) && Array.isArray(pz.seats) && pz.seats.length > 0) {
                        const uniqueR = new Set(pz.seats.map(s => s.row).filter(Boolean));
                        const uniqueC = new Set(pz.seats.map(s => s.col).filter(Boolean));
                        if (uniqueR.size > 0) sRows = uniqueR.size;
                        if (uniqueC.size > 0) sCols = uniqueC.size;
                        if (!sRows) {
                            const uniqueY = new Set(pz.seats.map(s => Math.round(s.y || 0)));
                            if (uniqueY.size > 0) sRows = uniqueY.size;
                        }
                        if (!sCols) {
                            const uniqueX = new Set(pz.seats.map(s => Math.round(s.x || 0)));
                            if (uniqueX.size > 0) sCols = uniqueX.size;
                        }
                    }

                    let detectedRowType = pz.seat_row_type || pz.row_type || null;
                    let detectedColType = pz.seat_col_type || pz.col_type || null;
                    if (!detectedRowType && Array.isArray(pz.seats) && pz.seats.length > 0) {
                        const hasEmptyRows = pz.seats.every(s => s.row === '' || s.row === null || s.row === undefined);
                        if (hasEmptyRows) {
                            detectedRowType = 'none';
                            if (!detectedColType) detectedColType = 'sequential';
                        }
                    }

                    const hasPts = Array.isArray(pz.points) && pz.points.length >= 3;

                    const isPresale = !!(pz.has_presale === true || pz.has_presale === 1 || pz.has_presale === '1' || pz.has_presale === 'true' || pz.presale_enabled === true || pz.presale_enabled === 'true' || pz.presale_enabled === 1);

                    this.zones.push({
                        id: pz.id || ('zone_' + Date.now() + '_' + idx),
                        name: pz.name || ('Zona ' + (idx + 1)),
                        capacity: parseInt(pz.capacity) || 100,
                        price: parseFloat(pz.price) || 50,
                        capacity_type: pz.capacity_type || 'Aforo General',
                        color: pz.color || defaultColors[idx % defaultColors.length],
                        label_x: (pz.label_x !== undefined && pz.label_x !== null && !isNaN(parseFloat(pz.label_x))) ? parseFloat(pz.label_x) : null,
                        label_y: (pz.label_y !== undefined && pz.label_y !== null && !isNaN(parseFloat(pz.label_y))) ? parseFloat(pz.label_y) : null,
                        presale_enabled: isPresale,
                        presale_discount: isPresale ? (parseFloat(pz.presale_discount) || 20) : (parseFloat(pz.presale_discount) || 0),
                        presale_price: isPresale ? (parseFloat(pz.presale_price) || null) : null,
                        presale_start_date: isPresale ? (pz.presale_start_date || null) : null,
                        presale_end_date: isPresale ? (pz.presale_end_date || null) : null,
                        presale_stock: isPresale ? (parseInt(pz.presale_stock) || null) : null,
                        points: hasPts ? pz.points : defaultPoints,
                        seats: Array.isArray(pz.seats) ? pz.seats : [],
                        subsectors: Array.isArray(pz.subsectors) ? pz.subsectors : [],
                        seat_rows: sRows,
                        seat_cols: sCols,
                        rows: sRows,
                        cols: sCols,
                        seat_row_type: detectedRowType || 'letters',
                        seat_col_type: detectedColType || 'numbers',
                        row_type: detectedRowType || 'letters',
                        col_type: detectedColType || 'numbers'
                    });
                });
            } else {
                const rows = document.querySelectorAll('#zonesTableBody .zone-row');
                if (rows.length > 0) {
                    rows.forEach((row, idx) => {
                        const capType = row.querySelector('.zone-capacity-type')?.value || 'Aforo General';
                        const name = row.querySelector('.zone-name-input')?.value?.trim() || capType;
                        const cap = parseInt(row.querySelector('.zone-capacity-input')?.value) || 100;
                        const price = parseFloat(row.querySelector('.zone-price-input')?.value) || 50;
                        
                        const presaleRow = row.nextElementSibling;
                        const isPresale = !!(presaleRow?.querySelector('.zone-presale-enabled')?.checked);
                        const presaleDisc = isPresale ? (parseFloat(presaleRow?.querySelector('.zone-presale-discount')?.value) || 20) : 0;
                        const presaleStart = isPresale ? (presaleRow?.querySelector('.zone-presale-start')?.value || null) : null;
                        const presaleEnd = isPresale ? (presaleRow?.querySelector('.zone-presale-end')?.value || null) : null;
                        const presaleStock = isPresale ? (parseInt(presaleRow?.querySelector('.zone-presale-stock')?.value) || null) : null;

                        const yOffset = 70 + (idx * 105);
                        const defaultPoints = [
                            { x: 348, y: yOffset },
                            { x: 652, y: yOffset },
                            { x: 652, y: yOffset + 80 },
                            { x: 348, y: yOffset + 80 }
                        ];

                        this.zones.push({
                            id: 'zone_' + Date.now() + '_' + idx,
                            name: name,
                            capacity: cap,
                            price: price,
                            capacity_type: capType,
                            color: defaultColors[idx % defaultColors.length],
                            label_x: null,
                            label_y: null,
                            presale_enabled: isPresale,
                            presale_discount: presaleDisc,
                            presale_start_date: presaleStart,
                            presale_end_date: presaleEnd,
                            presale_stock: presaleStock,
                            points: defaultPoints,
                            seats: []
                        });
                    });
                }
            }

            this.selectedZoneId = this.zones.length > 0 ? this.zones[0].id : null;
            this.selectedPointIdx = null;

            // Determinar modo activo según zonas guardadas
            if (hasInteractiveZones) {
                window.currentStep2ZoneMode = 'interactive';
                switchStep2Mode('interactive');
            } else {
                window.currentStep2ZoneMode = 'standard';
                switchStep2Mode('standard');
            }
        },

        isStageZone: function(z) {
            if (!z) return false;
            const nameUpper = String(z.name || '').toUpperCase().trim();
            const capUpper = String(z.capacity_type || '').toUpperCase().trim();
            return !!z.is_stage || 
                   !!z.is_area || 
                   nameUpper === 'ESCENARIO' || 
                   nameUpper === 'TARIMA' || 
                   nameUpper.includes('ESCENARIO') ||
                   nameUpper.includes('TARIMA') ||
                   capUpper === 'ESCENARIO' || 
                   capUpper === 'TARIMA' ||
                   z.type === 'stage';
        },

        syncToStandardTable: function() {
            const tbody = document.getElementById('zonesTableBody');
            if (!tbody) return;

            tbody.innerHTML = '';

            if (this.zones && this.zones.length > 0) {
                const todayStr = new Date().toISOString().split('T')[0];
                const futureDate = new Date();
                futureDate.setDate(futureDate.getDate() + 15);
                const futureStr = futureDate.toISOString().split('T')[0];

                const escapeStr = (str) => {
                    const p = document.createElement('p');
                    p.textContent = str || '';
                    return p.innerHTML;
                };

                this.zones.forEach((z) => {
                    // Omitir Escenario / Tarima de la tabla de tickets comercial
                    if (this.isStageZone(z)) return;

                    const isPresaleActive = !this.isStageZone(z) && !!(z.presale_enabled === true || z.has_presale === true || z.presale_enabled === 'true' || z.has_presale === 'true');
                    const hasSeatsAssigned = Array.isArray(z.seats) && z.seats.length > 0;
                    const isNumberedCapType = hasSeatsAssigned || z.capacity_type === 'Butacas Numeradas' || /butaca|numerad/i.test(String(z.capacity_type || ''));

                    const row = document.createElement('tr');
                    row.className = 'zone-row';
                    row.innerHTML = `
                        <td>
                            <select class="form-select-custom zone-capacity-type" style="font-size: 0.85rem; padding: 0.55rem;" onchange="if(typeof syncCourtesyZonesTable==='function') syncCourtesyZonesTable(); if(typeof syncQuotaSplitTable==='function') syncQuotaSplitTable(); if(typeof SeatMapEditor!=='undefined'&&typeof SeatMapEditor.syncFromStandardTable==='function')SeatMapEditor.syncFromStandardTable();">
                                @if(isset($capacityTypes) && count($capacityTypes) > 0)
                                    @foreach($capacityTypes as $ct)
                                        <option value="{{ is_array($ct) ? $ct['name'] : $ct->name }}" ${!isNumberedCapType && z.capacity_type === '{{ is_array($ct) ? $ct['name'] : $ct->name }}' ? 'selected' : ''}>
                                            🏟️ {{ is_array($ct) ? $ct['name'] : $ct->name }}
                                        </option>
                                    @endforeach
                                @else
                                    <option value="Aforo VIP" ${!isNumberedCapType && z.capacity_type === 'Aforo VIP' ? 'selected' : ''}>🏟️ Aforo VIP</option>
                                    <option value="Aforo Preferencial" ${!isNumberedCapType && z.capacity_type === 'Aforo Preferencial' ? 'selected' : ''}>🏟️ Aforo Preferencial</option>
                                    <option value="Aforo General" ${!isNumberedCapType && (!z.capacity_type || z.capacity_type === 'Aforo General') ? 'selected' : ''}>🏟️ Aforo General</option>
                                @endif
                                <option value="Butacas Numeradas" ${isNumberedCapType ? 'selected' : ''}>🪑 Butacas Numeradas</option>
                            </select>
                        </td>
                        <td>
                            <input type="text" class="form-input-custom zone-name-input" value="${escapeStr(z.name || '')}" style="font-size: 0.85rem; padding: 0.55rem;" oninput="if(typeof syncCourtesyZonesTable==='function') syncCourtesyZonesTable(); if(typeof syncQuotaSplitTable==='function') syncQuotaSplitTable(); if(typeof SeatMapEditor!=='undefined'&&typeof SeatMapEditor.syncFromStandardTable==='function') SeatMapEditor.syncFromStandardTable();">
                        </td>
                        <td>
                            <input type="number" class="form-input-custom zone-capacity-input" value="${z.capacity || 100}" min="1" style="font-size: 0.85rem; padding: 0.55rem;" oninput="if(typeof recalculateTotalCapacity==='function') recalculateTotalCapacity(); if(typeof syncCourtesyZonesTable==='function') syncCourtesyZonesTable(); if(typeof syncQuotaSplitTable==='function') syncQuotaSplitTable(); if(typeof SeatMapEditor!=='undefined'&&typeof SeatMapEditor.syncFromStandardTable==='function') SeatMapEditor.syncFromStandardTable();">
                        </td>
                        <td>
                            <input type="number" step="0.50" class="form-input-custom zone-price-input" value="${(parseFloat(z.price) || 0).toFixed(2)}" min="0" style="font-size: 0.85rem; padding: 0.55rem; color: #10B981; font-weight: 800;" oninput="if(typeof updateZonePresaleCalc==='function') updateZonePresaleCalc(this); if(typeof recalculateTotalCapacity==='function') recalculateTotalCapacity(); if(typeof syncCourtesyZonesTable==='function') syncCourtesyZonesTable(); if(typeof syncQuotaSplitTable==='function') syncQuotaSplitTable(); if(typeof SeatMapEditor!=='undefined'&&typeof SeatMapEditor.syncFromStandardTable==='function') SeatMapEditor.syncFromStandardTable();">
                        </td>
                        <td>
                            <button type="button" class="btn btn-sm btn-toggle-presale" style="background: ${isPresaleActive ? 'var(--color-primary-orange, #FF5500)' : 'rgba(255,85,0,0.15)'}; border: 1.5px solid #FF5500; color: ${isPresaleActive ? '#FFFFFF' : '#FF5500'}; font-size: 0.775rem; font-weight: 800; padding: 0.45rem 0.65rem; border-radius: 8px; width: 100%; text-align: center;" onclick="if(typeof toggleZonePresaleBox==='function') toggleZonePresaleBox(this)">
                                🔥 ${isPresaleActive ? 'Preventa Activa' : 'Configurar'}
                            </button>
                        </td>
                        <td style="text-align: center;">
                            <button type="button" class="dash-btn-icon-action btn-delete-action" onclick="if(typeof removeZoneRow==='function') removeZoneRow(this)" title="Eliminar Zona">🗑️</button>
                        </td>
                    `;


                    const presaleRow = document.createElement('tr');
                    presaleRow.className = 'zone-presale-row';
                    presaleRow.style.display = isPresaleActive ? 'table-row' : 'none';
                    presaleRow.style.background = 'rgba(255, 85, 0, 0.03)';
                    const pDisc = (z.presale_discount !== undefined && z.presale_discount !== null && parseFloat(z.presale_discount) > 0) ? parseFloat(z.presale_discount) : 20;
                    const discPrice = z.price ? (z.price * (1 - pDisc / 100)) : 0;

                    presaleRow.innerHTML = `
                        <td colspan="6" style="padding: 0.85rem 1.25rem; border-bottom: 1.5px solid rgba(255,85,0,0.25);">
                            <div style="background: rgba(15,23,42,0.8); border: 1.5px dashed rgba(255,85,0,0.4); border-radius: 12px; padding: 1rem 1.25rem;">
                                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.75rem;">
                                    <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; margin: 0;">
                                        <input type="checkbox" class="zone-presale-enabled" ${isPresaleActive ? 'checked' : ''} onchange="if(typeof togglePresaleInputs==='function') togglePresaleInputs(this)" style="accent-color: #FF5500; width: 18px; height: 18px;">
                                        <strong style="color: #FF5500; font-size: 0.875rem; text-transform: uppercase; letter-spacing: 0.5px;">🔥 Activar Preventa para esta Zona</strong>
                                    </label>
                                    <span class="presale-preview-badge" style="font-size: 0.75rem; font-weight: 800; color: ${isPresaleActive ? '#38BDF8' : '#94A3B8'}; background: rgba(255,255,255,0.08); padding: 3px 10px; border-radius: 6px;">
                                        ${isPresaleActive ? 'Preventa Activa' : 'Preventa Inactiva'}
                                    </span>
                                </div>
                                <div class="zone-presale-inputs-grid" style="display: grid; grid-template-columns: 1.3fr 1.35fr 1.4fr 1.4fr 1.2fr; gap: 0.85rem; ${isPresaleActive ? '' : 'opacity: 0.4; pointer-events: none;'}">
                                    <div style="min-width: 0;">
                                        <label style="font-size: 0.725rem; color: #CBD5E1; font-weight: 700; display: block; margin-bottom: 0.25rem;">% DESCUENTO</label>
                                        <input type="number" class="form-input-custom zone-presale-discount" value="${pDisc}" min="0" max="99" style="font-size: 0.85rem; padding: 0.45rem 0.4rem; text-align: center; width: 100%; box-sizing: border-box;" oninput="if(typeof updateZonePresaleCalc==='function') updateZonePresaleCalc(this, 'discount')">
                                    </div>
                                    <div style="min-width: 0;">
                                        <label style="font-size: 0.725rem; color: #CBD5E1; font-weight: 700; display: block; margin-bottom: 0.25rem;">PRECIO PREVENTA (S/)</label>
                                        <input type="number" step="0.50" class="form-input-custom zone-presale-price" value="${discPrice.toFixed(2)}" min="0" style="font-size: 0.85rem; padding: 0.45rem 0.4rem; text-align: center; color: #38BDF8; font-weight: 800; width: 100%; box-sizing: border-box;" oninput="if(typeof updateZonePresaleCalc==='function') updateZonePresaleCalc(this, 'price')">
                                    </div>
                                    <div style="min-width: 0;">
                                        <label style="font-size: 0.725rem; color: #CBD5E1; font-weight: 700; display: block; margin-bottom: 0.25rem;">FECHA INICIO</label>
                                        <input type="date" class="form-input-custom zone-presale-start" value="${z.presale_start_date || todayStr}" style="font-size: 0.825rem; padding: 0.45rem 0.5rem; width: 100%; box-sizing: border-box;">
                                    </div>
                                    <div style="min-width: 0;">
                                        <label style="font-size: 0.725rem; color: #CBD5E1; font-weight: 700; display: block; margin-bottom: 0.25rem;">FECHA FIN (LÍMITE)</label>
                                        <input type="date" class="form-input-custom zone-presale-end" value="${z.presale_end_date || futureStr}" style="font-size: 0.825rem; padding: 0.45rem 0.5rem; width: 100%; box-sizing: border-box;">
                                    </div>
                                    <div style="min-width: 0;">
                                        <label style="font-size: 0.725rem; color: #CBD5E1; font-weight: 700; display: block; margin-bottom: 0.25rem;">STOCK PREVENTA</label>
                                        <input type="number" class="form-input-custom zone-presale-stock" value="${z.presale_stock || ''}" min="0" style="font-size: 0.825rem; padding: 0.45rem 0.5rem; width: 100%; box-sizing: border-box;" placeholder="Hasta agotar">
                                    </div>
                                </div>
                            </div>
                        </td>
                    `;

                    tbody.appendChild(row);
                    tbody.appendChild(presaleRow);
                });
            }

            if (typeof recalculateTotalCapacity === 'function') recalculateTotalCapacity();
            if (typeof syncCourtesyZonesTable === 'function') syncCourtesyZonesTable();
        },

        syncFromStandardTable: function() {
            const rows = document.querySelectorAll('#zonesTableBody .zone-row');
            if (rows.length === 0) return;

            const defaultColors = ['#10B981', '#2563EB', '#38BDF8', '#78350F', '#F59E0B', '#EC4899', '#8B5CF6', '#FF5500'];
            const updatedZones = [];

            // Preservar escenarios y áreas estructurales existentes
            const existingStages = (this.zones || []).filter(z => this.isStageZone(z));

            rows.forEach((row, idx) => {
                const capType = row.querySelector('.zone-capacity-type')?.value || 'Aforo General';
                const name = row.querySelector('.zone-name-input')?.value?.trim() || ('Zona ' + (idx + 1));
                const cap = parseInt(row.querySelector('.zone-capacity-input')?.value) || 100;
                const price = parseFloat(row.querySelector('.zone-price-input')?.value) || 50;
                
                const presaleRow = row.nextElementSibling;
                const isPresale = !!(presaleRow?.querySelector('.zone-presale-enabled')?.checked);
                const presaleDisc = isPresale ? (parseFloat(presaleRow?.querySelector('.zone-presale-discount')?.value) || 20) : 0;
                const presalePriceVal = isPresale ? parseFloat(presaleRow?.querySelector('.zone-presale-price')?.value) : null;
                const presaleStart = isPresale ? (presaleRow?.querySelector('.zone-presale-start')?.value || null) : null;
                const presaleEnd = isPresale ? (presaleRow?.querySelector('.zone-presale-end')?.value || null) : null;
                const presaleStock = isPresale ? (parseInt(presaleRow?.querySelector('.zone-presale-stock')?.value) || null) : null;

                const existing = this.zones ? this.zones.find(ez => !this.isStageZone(ez) && (ez.name === name || ez.id === ('zone_' + idx))) : null;

                const yOffset = 70 + (idx * 105);
                const defaultPoints = [
                    { x: 348, y: yOffset },
                    { x: 652, y: yOffset },
                    { x: 652, y: yOffset + 80 },
                    { x: 348, y: yOffset + 80 }
                ];

                updatedZones.push({
                    id: existing ? existing.id : ('zone_' + Date.now() + '_' + idx),
                    name: name,
                    capacity: cap,
                    price: price,
                    capacity_type: capType,
                    color: existing ? existing.color : defaultColors[idx % defaultColors.length],
                    label_x: (existing && existing.label_x !== undefined && existing.label_x !== null) ? existing.label_x : null,
                    label_y: (existing && existing.label_y !== undefined && existing.label_y !== null) ? existing.label_y : null,
                    presale_enabled: isPresale,
                    presale_discount: isPresale ? presaleDisc : 0,
                    presale_price: isPresale ? (!isNaN(presalePriceVal) && presalePriceVal !== null ? presalePriceVal : (price * (1 - (presaleDisc / 100)))) : null,
                    presale_start_date: presaleStart,
                    presale_end_date: presaleEnd,
                    presale_stock: presaleStock,
                    points: (existing && Array.isArray(existing.points) && existing.points.length >= 3) ? existing.points : defaultPoints,
                    seats: existing ? (existing.seats || []) : [],
                    subsectors: existing && Array.isArray(existing.subsectors) ? existing.subsectors : [],
                    seat_rows: existing ? (existing.seat_rows || existing.rows) : null,
                    seat_cols: existing ? (existing.seat_cols || existing.cols) : null,
                    rows: existing ? (existing.rows || existing.seat_rows) : null,
                    cols: existing ? (existing.cols || existing.seat_cols) : null,
                    seat_row_type: existing ? (existing.seat_row_type || existing.row_type) : null,
                    seat_col_type: existing ? (existing.seat_col_type || existing.col_type) : null,
                    row_type: existing ? (existing.row_type || existing.seat_row_type) : null,
                    col_type: existing ? (existing.col_type || existing.seat_col_type) : null
                });
            });

            this.zones = [...existingStages, ...updatedZones];
            if (!this.selectedZoneId && this.zones.length > 0) {
                this.selectedZoneId = this.zones[0].id;
            }
            if (typeof this.render === 'function') {
                this.render();
            }
        },

        getExportZones: function() {
            return (this.zones || []).map(z => {
                const isStage = this.isStageZone(z);
                const isPresale = !isStage && !!(z.presale_enabled === true || z.presale_enabled === 'true' || z.presale_enabled === 1 || z.has_presale === true || z.has_presale === 'true');
                const pDisc = isPresale ? (parseFloat(z.presale_discount) || 0) : 0;
                let pPrice = null;
                if (isPresale) {
                    if (z.presale_price !== undefined && z.presale_price !== null && !isNaN(parseFloat(z.presale_price)) && parseFloat(z.presale_price) > 0) {
                        pPrice = parseFloat(z.presale_price);
                    } else if (z.price) {
                        pPrice = parseFloat((z.price * (1 - (pDisc / 100))).toFixed(2));
                    } else {
                        pPrice = 0;
                    }
                }

                return {
                    id: z.id,
                    name: z.name || (isStage ? 'ESCENARIO' : 'Zona'),
                    capacity_type: isStage ? 'Escenario' : (z.capacity_type || 'Aforo General'),
                    capacity: isStage ? 0 : (parseInt(z.capacity) || 0),
                    price: isStage ? 0 : (parseFloat(z.price) || 0),
                    is_stage: isStage,
                    is_area: isStage,
                    type: isStage ? 'stage' : (z.type || 'zone'),
                    zone_mode: 'interactive',
                    is_interactive: true,
                    color: z.color || (isStage ? '#334155' : '#FF5500'),
                    label_x: (z.label_x !== undefined && z.label_x !== null && !isNaN(parseFloat(z.label_x))) ? Math.round(z.label_x) : null,
                    label_y: (z.label_y !== undefined && z.label_y !== null && !isNaN(parseFloat(z.label_y))) ? Math.round(z.label_y) : null,
                    points: Array.isArray(z.points) ? z.points : [],
                    has_presale: isPresale,
                    presale_discount: pDisc,
                    presale_price: pPrice,
                    presale_start_date: isPresale ? (z.presale_start_date || null) : null,
                    presale_end_date: isPresale ? (z.presale_end_date || null) : null,
                    presale_stock: isPresale ? (parseInt(z.presale_stock) || null) : null,
                    seats: isStage ? [] : (Array.isArray(z.seats) ? z.seats : []),
                    subsectors: isStage ? [] : (Array.isArray(z.subsectors) ? z.subsectors.map(sub => {
                        const subCount = Array.isArray(z.seats) ? z.seats.filter(s => s.subsector_id === sub.id).length : 0;
                        return { ...sub, capacity: subCount };
                    }).filter(sub => sub.capacity > 0) : []),
                    seat_rows: isStage ? null : (parseInt(z.seat_rows || z.rows) || null),
                    seat_cols: isStage ? null : (parseInt(z.seat_cols || z.cols) || null),
                    rows: isStage ? null : (parseInt(z.seat_rows || z.rows) || null),
                    cols: isStage ? null : (parseInt(z.seat_cols || z.cols) || null),
                    seat_row_type: isStage ? null : (z.seat_row_type || z.row_type || null),
                    seat_col_type: isStage ? null : (z.seat_col_type || z.col_type || null),
                    row_type: isStage ? null : (z.seat_row_type || z.row_type || null),
                    col_type: isStage ? null : (z.seat_col_type || z.col_type || null)
                };
            });
        },

        /**
         * Retorna la lista de entradas/sectores vendibles expandiendo subsectores cuando existen.
         * Si una zona no tiene subsectores, se retorna tal cual (100% retrocompatible).
         */
        getSellableZones: function() {
            const expanded = [];
            (this.zones || []).forEach(z => {
                if (this.isStageZone(z)) return;
                const subs = Array.isArray(z.subsectors) ? z.subsectors : [];
                const seats = Array.isArray(z.seats) ? z.seats : [];

                if (subs.length === 0 || seats.length === 0) {
                    expanded.push(z);
                    return;
                }

                const subMap = {};
                subs.forEach(s => { if (s && s.id) subMap[s.id] = { sub: s, seats: [] }; });
                const baseSeats = [];

                seats.forEach(seat => {
                    if (seat.subsector_id && subMap[seat.subsector_id]) {
                        subMap[seat.subsector_id].seats.push(seat);
                    } else {
                        baseSeats.push(seat);
                    }
                });

                const hasAssigned = Object.values(subMap).some(item => item.seats.length > 0);
                if (!hasAssigned) {
                    expanded.push(z);
                    return;
                }

                if (baseSeats.length > 0) {
                    expanded.push({
                        ...z,
                        capacity: baseSeats.length,
                        seats: baseSeats,
                        is_subsector: false,
                        parent_zone_id: z.id,
                        parent_zone_name: z.name
                    });
                }

                subs.forEach(sub => {
                    const entry = subMap[sub.id];
                    if (!entry || entry.seats.length === 0) return;
                    expanded.push({
                        id: sub.id,
                        name: sub.name,
                        capacity_type: 'Butacas Numeradas',
                        capacity: entry.seats.length,
                        price: (sub.price !== undefined && sub.price !== null) ? parseFloat(sub.price) : (parseFloat(z.price) || 0),
                        color: sub.color || z.color,
                        seats: entry.seats,
                        presale_enabled: z.presale_enabled,
                        presale_discount: z.presale_discount,
                        presale_price: z.presale_price,
                        presale_start_date: z.presale_start_date,
                        presale_end_date: z.presale_end_date,
                        is_subsector: true,
                        subsector_id: sub.id,
                        parent_zone_id: z.id,
                        parent_zone_name: z.name
                    });
                });
            });
            return expanded;
        },

        setTool: function(toolName) {
            this.currentTool = toolName;
            this.drawingPoints = [];
            this.rectStartPoint = null;
            this.selectedPointIdx = null;

            document.querySelectorAll('.tool-btn').forEach(btn => btn.classList.remove('active'));
            const activeBtn = document.getElementById('toolBtn' + toolName.charAt(0).toUpperCase() + toolName.slice(1));
            if (activeBtn) activeBtn.classList.add('active');

            const indicator = document.getElementById('canvasModeIndicator');
            const polygonActionPill = document.getElementById('polygonActionPill');
            const viewport = document.getElementById('seatMapViewport');

            if (toolName === 'select') {
                if (indicator) {
                    indicator.innerHTML = '🖐️ Modo Selección / Mover';
                    indicator.className = 'dash-badge-custom badge-blue';
                }
                if (polygonActionPill) polygonActionPill.style.display = 'none';
                if (viewport) viewport.style.cursor = 'default';
            } else if (toolName === 'select_seats') {
                if (indicator) {
                    indicator.innerHTML = '🪑 Marcando Butacas (Clic o arrastra un recuadro)';
                    indicator.className = 'dash-badge-custom badge-green';
                }
                if (polygonActionPill) polygonActionPill.style.display = 'none';
                if (viewport) viewport.style.cursor = 'crosshair';
            } else if (toolName === 'polygon') {
                if (indicator) {
                    indicator.innerHTML = '📐 Trazando Polígono';
                    indicator.className = 'dash-badge-custom badge-orange';
                }
                if (polygonActionPill) polygonActionPill.style.display = 'inline-flex';
                if (viewport) viewport.style.cursor = 'crosshair';
            } else if (toolName === 'rect') {
                if (indicator) {
                    indicator.innerHTML = '⏹️ Trazando Rectángulo';
                    indicator.className = 'dash-badge-custom badge-orange';
                }
                if (polygonActionPill) polygonActionPill.style.display = 'none';
                if (viewport) viewport.style.cursor = 'crosshair';
            }

            this.render();
        },

        showContextMenu: function(e, zoneId) {
            this.selectedZoneId = zoneId;
            this.selectedPointIdx = null;
            this.render();

            const zone = this.getSelectedZone();
            if (!zone) return;

            const menu = document.getElementById('zoneContextMenu');
            const nameEl = document.getElementById('ctxMenuZoneName');
            const subEl = document.getElementById('ctxMenuZoneSub');

            if (nameEl) nameEl.textContent = zone.name;
            if (subEl) subEl.textContent = `${zone.capacity_type} • S/ ${zone.price.toFixed(2)}`;

            if (menu) {
                menu.style.display = 'block';
                let x = e.clientX;
                let y = e.clientY;

                const menuW = 230;
                const menuH = 260;
                if (x + menuW > window.innerWidth) x = window.innerWidth - menuW - 10;
                if (y + menuH > window.innerHeight) y = window.innerHeight - menuH - 10;

                menu.style.left = `${x}px`;
                menu.style.top = `${y}px`;
            }
        },

        hideContextMenu: function() {
            const menu = document.getElementById('zoneContextMenu');
            if (menu) menu.style.display = 'none';
        },

        autoVectorizeSelectedSingleZone: function() {
            this.hideContextMenu();
            const z = this.getSelectedZone();
            if (!z) return;

            const refImgSrc = document.getElementById('reference_image')?.value || document.getElementById('seatMapBgImage')?.src;
            if (!refImgSrc) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Sin Plano Cargado',
                        text: 'Sube una imagen de plano para poder calcar esta zona con visión artificial.',
                        background: '#14141E',
                        color: '#FFFFFF'
                    });
                }
                return;
            }

            const img = new Image();
            img.crossOrigin = 'Anonymous';
            img.onload = () => {
                try {
                    const containerW = 1000;
                    const containerH = 650;
                    const natW = img.naturalWidth || img.width || 500;
                    const natH = img.naturalHeight || img.height || 650;
                    const imgAspect = natW / natH;
                    const containerAspect = containerW / containerH;

                    let renderW, renderH, offsetX, offsetY;
                    if (imgAspect > containerAspect) {
                        renderW = containerW;
                        renderH = containerW / imgAspect;
                        offsetX = 0;
                        offsetY = (containerH - renderH) / 2;
                    } else {
                        renderH = containerH;
                        renderW = containerH * imgAspect;
                        offsetX = (containerW - renderW) / 2;
                        offsetY = 0;
                    }

                    const xs = z.points.map(p => p.x);
                    const ys = z.points.map(p => p.y);
                    const minX = Math.min(...xs);
                    const maxX = Math.max(...xs);
                    const minY = Math.min(...ys);
                    const maxY = Math.max(...ys);

                    const scanW = 320;
                    const scanH = Math.round(320 * (natH / natW));
                    const canvas = document.createElement('canvas');
                    canvas.width = scanW;
                    canvas.height = scanH;
                    const ctx = canvas.getContext('2d', { willReadFrequently: true });
                    ctx.drawImage(img, 0, 0, scanW, scanH);
                    const imgData = ctx.getImageData(0, 0, scanW, scanH);
                    const data = imgData.data;

                    const scanMinX = Math.max(0, Math.round(((minX - offsetX) / renderW) * scanW));
                    const scanMaxX = Math.min(scanW - 1, Math.round(((maxX - offsetX) / renderW) * scanW));
                    const scanMinY = Math.max(0, Math.round(((minY - offsetY) / renderH) * scanH));
                    const scanMaxY = Math.min(scanH - 1, Math.round(((maxY - offsetY) / renderH) * scanH));

                    const pixels = [];
                    let sumR = 0, sumG = 0, sumB = 0;

                    for (let y = scanMinY; y <= scanMaxY; y++) {
                        for (let x = scanMinX; x <= scanMaxX; x++) {
                            const idx = (y * scanW + x) * 4;
                            const r = data[idx], g = data[idx + 1], b = data[idx + 2], a = data[idx + 3];

                            if (a < 50 || (r > 230 && g > 230 && b > 230) || (r < 32 && g < 32 && b < 32)) continue;

                            const bucketId = this.classifyPixelColor(r, g, b);
                            if (bucketId > 0) {
                                pixels.push(y * scanW + x);
                                sumR += r;
                                sumG += g;
                                sumB += b;
                            }
                        }
                    }

                    if (pixels.length > 20) {
                        const blob = {
                            pixels: pixels,
                            avgColor: {
                                r: Math.round(sumR / pixels.length),
                                g: Math.round(sumG / pixels.length),
                                b: Math.round(sumB / pixels.length)
                            }
                        };
                        const fittedZone = this.fitGeometricShapeToBlob(blob, scanW, scanH, offsetX, offsetY, renderW, renderH, containerW, containerH, 0);
                        if (fittedZone && fittedZone.points && fittedZone.points.length >= 3) {
                            z.points = fittedZone.points;
                            z.color = fittedZone.color;
                            this.render();
                            this.syncToStandardTable();
                            if (typeof Swal !== 'undefined') {
                                Swal.fire({
                                    icon: 'success',
                                    title: '⚡ Zona Calcada de la Imagen',
                                    text: `Se extrajo el contorno real de ${z.name} directamente desde el plano.`,
                                    timer: 2000,
                                    showConfirmButton: false,
                                    background: '#14141E',
                                    color: '#FFFFFF'
                                });
                            }
                        }
                    }
                } catch (err) {
                    console.warn('Error al auto-vectorizar zona individual:', err);
                }
            };
            img.src = refImgSrc;
        },

        convertSelectedZoneToRect: function() {
            this.hideContextMenu();
            const z = this.getSelectedZone();
            if (!z || !z.points || z.points.length < 3) return;

            const xs = z.points.map(p => p.x);
            const ys = z.points.map(p => p.y);
            const minX = Math.min(...xs);
            const maxX = Math.max(...xs);
            const minY = Math.min(...ys);
            const maxY = Math.max(...ys);

            z.points = [
                { x: minX, y: minY },
                { x: maxX, y: minY },
                { x: maxX, y: maxY },
                { x: minX, y: maxY }
            ];

            this.render();
            this.syncToStandardTable();
        },

        convertSelectedZoneToSquare: function() {
            this.hideContextMenu();
            const z = this.getSelectedZone();
            if (!z || !z.points || z.points.length < 3) return;

            const xs = z.points.map(p => p.x);
            const ys = z.points.map(p => p.y);
            const minX = Math.min(...xs);
            const maxX = Math.max(...xs);
            const minY = Math.min(...ys);
            const maxY = Math.max(...ys);
            const size = Math.max(80, Math.round((maxX - minX + maxY - minY) / 2));

            z.points = [
                { x: minX, y: minY },
                { x: minX + size, y: minY },
                { x: minX + size, y: minY + size },
                { x: minX, y: minY + size }
            ];

            this.render();
            this.syncToStandardTable();
        },

        convertSelectedZoneToArc: function() {
            this.hideContextMenu();
            const z = this.getSelectedZone();
            if (!z || !z.points || z.points.length < 3) return;

            const xs = z.points.map(p => p.x);
            const ys = z.points.map(p => p.y);
            const minX = Math.min(...xs);
            const maxX = Math.max(...xs);
            const minY = Math.min(...ys);
            const cx = (minX + maxX) / 2;
            const w = maxX - minX;
            const innerR = Math.max(30, w * 0.38);
            const outerR = w * 0.52;

            z.points = this.createCurvedArcPoints(cx, minY - 25, innerR, outerR, 8, 172, 14);

            this.render();
            this.syncToStandardTable();
        },

        convertSelectedZoneToLateral: function() {
            this.hideContextMenu();
            const z = this.getSelectedZone();
            if (!z || !z.points || z.points.length < 3) return;

            const xs = z.points.map(p => p.x);
            const ys = z.points.map(p => p.y);
            const minX = Math.min(...xs);
            const maxX = Math.max(...xs);
            const minY = Math.min(...ys);
            const maxY = Math.max(...ys);
            const cy = (minY + maxY) / 2;
            const isLeft = (minX < 450);

            z.points = [
                { x: minX, y: minY },
                { x: maxX, y: minY },
                { x: isLeft ? maxX : Math.round(maxX + 12), y: cy },
                { x: maxX, y: maxY },
                { x: minX, y: maxY },
                { x: isLeft ? Math.round(minX - 12) : minX, y: cy }
            ];

            this.render();
            this.syncToStandardTable();
        },

        autoVectorize: function() {
            const refImgSrc = document.getElementById('reference_image')?.value || document.getElementById('seatMapBgImage')?.src;
            
            if (!refImgSrc) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'info',
                        title: 'Sin Plano Cargado',
                        text: 'Sube una imagen de tu plano para auto-detectar y vectorizar las zonas.',
                        background: '#14141E',
                        color: '#FFFFFF'
                    });
                }
                return;
            }

            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: '⚡ Analizando Plano...',
                    text: 'Extrayendo y calcando los contornos reales del plano...',
                    allowOutsideClick: false,
                    didOpen: () => { Swal.showLoading(); },
                    background: '#14141E',
                    color: '#FFFFFF'
                });
            }

            const img = new Image();
            img.crossOrigin = 'Anonymous';
            img.onload = () => {
                try {
                    const detectedZones = this.processImageAndExtractZones(img);
                    if (detectedZones && detectedZones.length > 0) {
                        this.zones = detectedZones;
                        this.selectedZoneId = this.zones[0]?.id || null;
                        this.selectedPointIdx = null;
                        this.setTool('select');
                        this.render();
                        this.syncToStandardTable();

                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'success',
                                title: `⚡ ¡${detectedZones.length} Zonas Calcadas de la Imagen!`,
                                text: 'Se extrajeron los contornos reales directamente de los sectores de tu imagen.',
                                timer: 2800,
                                showConfirmButton: false,
                                background: '#14141E',
                                color: '#FFFFFF'
                            });
                        }
                    }
                } catch (err) {
                    console.warn('Error en vectorización por computadora:', err);
                }
            };
            img.src = refImgSrc;
        },

        processImageAndExtractZones: function(img) {
            const containerW = 1000;
            const containerH = 650;
            const natW = img.naturalWidth || img.width || 500;
            const natH = img.naturalHeight || img.height || 650;
            const imgAspect = natW / natH;
            const containerAspect = containerW / containerH;

            let renderW, renderH, offsetX, offsetY;
            if (imgAspect > containerAspect) {
                renderW = containerW;
                renderH = containerW / imgAspect;
                offsetX = 0;
                offsetY = (containerH - renderH) / 2;
            } else {
                renderH = containerH;
                renderW = containerH * imgAspect;
                offsetX = (containerW - renderW) / 2;
                offsetY = 0;
            }

            const scanW = 320;
            const scanH = Math.round(320 * (natH / natW));
            const canvas = document.createElement('canvas');
            canvas.width = scanW;
            canvas.height = scanH;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(img, 0, 0, scanW, scanH);
            const imgData = ctx.getImageData(0, 0, scanW, scanH);
            const data = imgData.data;

            const colorMap = new Int16Array(scanW * scanH);
            const colorBuckets = {};

            for (let y = 0; y < scanH; y++) {
                for (let x = 0; x < scanW; x++) {
                    const idx = (y * scanW + x) * 4;
                    const r = data[idx], g = data[idx + 1], b = data[idx + 2], a = data[idx + 3];

                    if (a < 50 || (r > 230 && g > 230 && b > 230) || (r < 32 && g < 32 && b < 32)) {
                        colorMap[y * scanW + x] = 0;
                        continue;
                    }

                    const bucketId = this.classifyPixelColor(r, g, b);
                    if (bucketId > 0) {
                        colorMap[y * scanW + x] = bucketId;
                        if (!colorBuckets[bucketId]) colorBuckets[bucketId] = { count: 0, r: 0, g: 0, b: 0 };
                        colorBuckets[bucketId].count++;
                        colorBuckets[bucketId].r += r;
                        colorBuckets[bucketId].g += g;
                        colorBuckets[bucketId].b += b;
                    } else {
                        colorMap[y * scanW + x] = 0;
                    }
                }
            }

            const visited = new Uint8Array(scanW * scanH);
            const minBlobSize = Math.max(100, Math.round(scanW * scanH * 0.012));
            const rawBlobs = [];

            for (let y = 0; y < scanH; y++) {
                for (let x = 0; x < scanW; x++) {
                    const pIdx = y * scanW + x;
                    const colorId = colorMap[pIdx];

                    if (colorId > 0 && !visited[pIdx]) {
                        const queue = [pIdx];
                        visited[pIdx] = 1;
                        const blobPixels = [];
                        let sumR = 0, sumG = 0, sumB = 0;

                        let head = 0;
                        while(head < queue.length) {
                            const cur = queue[head++];
                            blobPixels.push(cur);
                            const cx = cur % scanW;
                            const cy = Math.floor(cur / scanW);
                            const dataIdx = cur * 4;
                            sumR += data[dataIdx];
                            sumG += data[dataIdx + 1];
                            sumB += data[dataIdx + 2];

                            const neighbors = [
                                cy > 0 ? cur - scanW : -1,
                                cy < scanH - 1 ? cur + scanW : -1,
                                cx > 0 ? cur - 1 : -1,
                                cx < scanW - 1 ? cur + 1 : -1
                            ];

                            for (const n of neighbors) {
                                if (n >= 0 && !visited[n] && colorMap[n] === colorId) {
                                    visited[n] = 1;
                                    queue.push(n);
                                }
                            }
                        }

                        if (blobPixels.length >= minBlobSize) {
                            rawBlobs.push({
                                colorId: colorId,
                                size: blobPixels.length,
                                pixels: blobPixels,
                                avgColor: {
                                    r: Math.round(sumR / blobPixels.length),
                                    g: Math.round(sumG / blobPixels.length),
                                    b: Math.round(sumB / blobPixels.length)
                                }
                            });
                        }
                    }
                }
            }

            if (rawBlobs.length === 0) return null;

            const newZones = [];
            rawBlobs.forEach((blob, bIdx) => {
                const zone = this.fitGeometricShapeToBlob(blob, scanW, scanH, offsetX, offsetY, renderW, renderH, containerW, containerH, bIdx);
                if (zone) newZones.push(zone);
            });

            return newZones.length > 0 ? newZones : null;
        },

        fitGeometricShapeToBlob: function(blob, scanW, scanH, offsetX, offsetY, renderW, renderH, containerW, containerH, idx) {
            const rawMask = new Uint8Array(scanW * scanH);
            blob.pixels.forEach(p => rawMask[p] = 1);
            const solidMask = this.fillHolesInMask(rawMask, scanW, scanH);

            const rawContour = this.traceContour(solidMask, scanW, scanH);
            if (rawContour.length < 4) return null;

            let simplified = this.douglasPeucker(rawContour, 1.8);
            if (simplified.length < 3) return null;

            if (simplified.length > 5) {
                simplified = this.chaikinSmooth(simplified, 1);
            }

            const points = simplified.map(pt => ({
                x: Math.round(offsetX + (pt.x / scanW) * renderW),
                y: Math.round(offsetY + (pt.y / scanH) * renderH)
            }));

            const xs = points.map(p => p.x);
            const ys = points.map(p => p.y);
            const cx = xs.reduce((a, b) => a + b, 0) / xs.length;
            const cy = ys.reduce((a, b) => a + b, 0) / ys.length;

            const relX = cx / containerW;
            const relY = cy / containerH;

            let capacityType = 'Campo';
            let price = 50.00;
            let capacity = 100;

            if (relX < 0.36 || relX > 0.64) {
                capacityType = 'Tribuna';
                price = 65.00;
                capacity = 300;
            } else if (relY >= 0.70) {
                capacityType = 'Graderías';
                price = 40.00;
                capacity = 400;
            } else if (relY < 0.35) {
                capacityType = 'Campo';
                price = 120.00;
                capacity = 150;
            } else if (relY < 0.52) {
                capacityType = 'Campo';
                price = 90.00;
                capacity = 200;
            } else {
                capacityType = 'Campo';
                price = 70.00;
                capacity = 250;
            }

            const zoneName = capacityType;
            const hexColor = this.rgbToHex(blob.avgColor.r, blob.avgColor.g, blob.avgColor.b);

            return {
                id: 'zone_auto_' + Date.now() + '_' + idx,
                name: zoneName,
                capacity: capacity,
                price: price,
                capacity_type: capacityType,
                color: hexColor,
                presale_enabled: false,
                presale_discount: 20,
                points: points,
                seats: []
            };
        },

        fillHolesInMask: function(mask, w, h) {
            const isOuterBg = new Uint8Array(w * h);
            const queue = [];

            for (let x = 0; x < w; x++) {
                if (!mask[x]) { isOuterBg[x] = 1; queue.push(x); }
                const bIdx = (h - 1) * w + x;
                if (!mask[bIdx]) { isOuterBg[bIdx] = 1; queue.push(bIdx); }
            }
            for (let y = 0; y < h; y++) {
                const lIdx = y * w;
                if (!mask[lIdx] && !isOuterBg[lIdx]) { isOuterBg[lIdx] = 1; queue.push(lIdx); }
                const rIdx = y * w + (w - 1);
                if (!mask[rIdx] && !isOuterBg[rIdx]) { isOuterBg[rIdx] = 1; queue.push(rIdx); }
            }

            let head = 0;
            while (head < queue.length) {
                const cur = queue[head++];
                const cx = cur % w;
                const cy = Math.floor(cur / w);

                const neighbors = [
                    cy > 0 ? cur - w : -1,
                    cy < h - 1 ? cur + w : -1,
                    cx > 0 ? cur - 1 : -1,
                    cx < w - 1 ? cur + 1 : -1
                ];

                for (const n of neighbors) {
                    if (n >= 0 && !mask[n] && !isOuterBg[n]) {
                        isOuterBg[n] = 1;
                        queue.push(n);
                    }
                }
            }

            const solidMask = new Uint8Array(w * h);
            for (let i = 0; i < w * h; i++) {
                if (!isOuterBg[i]) solidMask[i] = 1;
            }
            return solidMask;
        },

        chaikinSmooth: function(points, iterations = 1) {
            if (points.length < 3) return points;
            let current = points;

            for (let it = 0; it < iterations; it++) {
                const next = [];
                const n = current.length;

                for (let i = 0; i < n; i++) {
                    const p0 = current[i];
                    const p1 = current[(i + 1) % n];

                    next.push({
                        x: Math.round(0.75 * p0.x + 0.25 * p1.x),
                        y: Math.round(0.75 * p0.y + 0.25 * p1.y)
                    });
                    next.push({
                        x: Math.round(0.25 * p0.x + 0.75 * p1.x),
                        y: Math.round(0.25 * p0.y + 0.75 * p1.y)
                    });
                }
                current = next;
            }
            return current;
        },

        traceContour: function(mask, w, h) {
            let startX = -1, startY = -1;
            for (let y = 0; y < h; y++) {
                for (let x = 0; x < w; x++) {
                    if (mask[y * w + x]) {
                        startX = x;
                        startY = y;
                        break;
                    }
                }
                if (startX !== -1) break;
            }
            if (startX === -1) return [];

            const contour = [];
            let cx = startX, cy = startY;
            let dir = 0;
            const dx = [1, 1, 0, -1, -1, -1, 0, 1];
            const dy = [0, 1, 1, 1, 0, -1, -1, -1];

            let steps = 0;
            const maxSteps = w * h;

            do {
                contour.push({ x: cx, y: cy });
                let found = false;
                for (let i = 0; i < 8; i++) {
                    const checkDir = (dir + i) % 8;
                    const nx = cx + dx[checkDir];
                    const ny = cy + dy[checkDir];
                    if (nx >= 0 && nx < w && ny >= 0 && ny < h && mask[ny * w + nx]) {
                        cx = nx;
                        cy = ny;
                        dir = (checkDir + 5) % 8;
                        found = true;
                        break;
                    }
                }
                if (!found) break;
                steps++;
            } while ((cx !== startX || cy !== startY) && steps < maxSteps);

            return contour;
        },

        douglasPeucker: function(points, epsilon) {
            if (points.length <= 2) return points;

            let maxDist = 0;
            let index = 0;
            const p1 = points[0];
            const p2 = points[points.length - 1];

            for (let i = 1; i < points.length - 1; i++) {
                const p = points[i];
                const dist = this.perpendicularDistance(p, p1, p2);
                if (dist > maxDist) {
                    maxDist = dist;
                    index = i;
                }
            }

            if (maxDist > epsilon) {
                const left = this.douglasPeucker(points.slice(0, index + 1), epsilon);
                const right = this.douglasPeucker(points.slice(index), epsilon);
                return left.slice(0, left.length - 1).concat(right);
            } else {
                return [p1, p2];
            }
        },

        perpendicularDistance: function(p, p1, p2) {
            const dx = p2.x - p1.x;
            const dy = p2.y - p1.y;
            if (dx === 0 && dy === 0) return Math.hypot(p.x - p1.x, p.y - p1.y);
            const num = Math.abs(dy * p.x - dx * p.y + p2.x * p1.y - p2.y * p1.x);
            return num / Math.hypot(dx, dy);
        },

        classifyPixelColor: function(r, g, b) {
            const max = Math.max(r, g, b) / 255;
            const min = Math.min(r, g, b) / 255;
            const d = max - min;

            if (d < 0.12) return 0;

            let h = 0;
            if (max === r / 255) h = ((g / 255 - b / 255) / d) % 6;
            else if (max === g / 255) h = (b / 255 - r / 255) / d + 2;
            else h = (r / 255 - g / 255) / d + 4;
            h = Math.round(h * 60);
            if (h < 0) h += 360;

            if (h >= 345 || h < 18) return 1;
            if (h >= 18 && h < 46) return 2;
            if (h >= 46 && h < 75) return 3;
            if (h >= 75 && h < 160) return 4;
            if (h >= 160 && h < 200) return 5;
            if (h >= 200 && h < 260) return 6;
            if (h >= 260 && h < 345) return 7;

            return 0;
        },

        rgbToHex: function(r, g, b) {
            return '#' + [r, g, b].map(x => x.toString(16).padStart(2, '0')).join('');
        },

        createStageZone: function() {
            const newId = 'zone_stage_' + Date.now();
            const newZone = {
                id: newId,
                name: 'ESCENARIO',
                capacity: 0,
                price: 0,
                capacity_type: 'Escenario',
                is_stage: true,
                is_area: true,
                type: 'stage',
                color: '#334155',
                presale_enabled: false,
                presale_discount: 0,
                points: [
                    { x: 370, y: 25 },
                    { x: 630, y: 25 },
                    { x: 630, y: 95 },
                    { x: 370, y: 95 }
                ],
                seats: []
            };

            this.zones.push(newZone);
            this.selectedZoneId = newId;
            this.selectedPointIdx = null;
            this.setTool('select');
            this.render();
            this.syncToStandardTable();
        },

        createCurvedArcPoints: function(cx, cy, innerR, outerR, startAngleDeg, endAngleDeg, segments = 14) {
            const points = [];
            const startRad = (startAngleDeg * Math.PI) / 180;
            const endRad = (endAngleDeg * Math.PI) / 180;

            for (let i = 0; i <= segments; i++) {
                const angle = startRad + (i / segments) * (endRad - startRad);
                points.push({
                    x: Math.round(cx + Math.cos(angle) * outerR),
                    y: Math.round(cy + Math.sin(angle) * outerR)
                });
            }

            for (let i = segments; i >= 0; i--) {
                const angle = startRad + (i / segments) * (endRad - startRad);
                points.push({
                    x: Math.round(cx + Math.cos(angle) * innerR),
                    y: Math.round(cy + Math.sin(angle) * innerR)
                });
            }

            return points;
        },

        createCurvedArcZone: function() {
            const count = this.zones.length + 1;
            const colors = ['#F59E0B', '#78350F', '#38BDF8', '#EC4899', '#10B981', '#FF5500'];
            const newId = 'zone_arc_' + Date.now();

            const arcPoints = this.createCurvedArcPoints(500, 360, 160, 220, 0, 180, 14);

            const newZone = {
                id: newId,
                name: 'Graderías',
                capacity: 250,
                price: 45.00,
                capacity_type: 'Graderías',
                color: colors[(count - 1) % colors.length],
                presale_enabled: false,
                presale_discount: 20,
                points: arcPoints,
                seats: []
            };

            this.zones.push(newZone);
            this.selectedZoneId = newId;
            this.selectedPointIdx = null;
            this.setTool('select');
            this.render();
            this.syncToStandardTable();
        },

        createLateralStandZone: function() {
            const count = this.zones.length + 1;
            const newId = 'zone_lateral_' + Date.now();
            const isLeft = (count % 2 === 1);

            const x1 = isLeft ? 230 : 660;
            const x2 = isLeft ? 340 : 770;
            const points = [
                { x: x1, y: 110 },
                { x: x2, y: 110 },
                { x: isLeft ? Math.round(x2) : Math.round(x2 + 10), y: 275 },
                { x: x2, y: 440 },
                { x: x1, y: 440 },
                { x: isLeft ? Math.round(x1 - 10) : Math.round(x1), y: 275 }
            ];

            const newZone = {
                id: newId,
                name: 'Tribuna',
                capacity: 300,
                price: 60.00,
                capacity_type: 'Tribuna',
                color: isLeft ? '#EC4899' : '#8B5CF6',
                presale_enabled: false,
                presale_discount: 20,
                points: points,
                seats: []
            };

            this.zones.push(newZone);
            this.selectedZoneId = newId;
            this.selectedPointIdx = null;
            this.setTool('select');
            this.render();
            this.syncToStandardTable();
        },

        createRectangleZone: function() {
            const count = this.zones.length + 1;
            const colors = ['#FF5500', '#2563EB', '#10B981', '#F59E0B', '#8B5CF6', '#EC4899', '#38BDF8'];
            const offset = ((count - 1) * 20) % 120;
            const newId = 'zone_rect_' + Date.now();

            const newZone = {
                id: newId,
                name: 'Campo',
                capacity: 100,
                price: 50.00,
                capacity_type: 'Campo',
                color: colors[(count - 1) % colors.length],
                presale_enabled: false,
                presale_discount: 20,
                points: [
                    { x: 360 + offset, y: 200 + offset },
                    { x: 640 + offset, y: 200 + offset },
                    { x: 640 + offset, y: 320 + offset },
                    { x: 360 + offset, y: 320 + offset }
                ],
                seats: []
            };

            this.zones.push(newZone);
            this.selectedZoneId = newId;
            this.selectedPointIdx = null;
            this.setTool('select');
            this.render();
            this.syncToStandardTable();
        },

        createSquareZone: function() {
            const count = this.zones.length + 1;
            const colors = ['#10B981', '#2563EB', '#38BDF8', '#78350F', '#F59E0B', '#EC4899', '#8B5CF6', '#FF5500'];
            const offset = ((count - 1) * 20) % 120;
            const newId = 'zone_sq_' + Date.now();

            const newZone = {
                id: newId,
                name: 'Sector ' + count,
                capacity: 100,
                price: 50.00,
                capacity_type: 'General',
                color: colors[(count - 1) % colors.length],
                presale_enabled: false,
                presale_discount: 20,
                points: [
                    { x: 410 + offset, y: 200 + offset },
                    { x: 590 + offset, y: 200 + offset },
                    { x: 590 + offset, y: 380 + offset },
                    { x: 410 + offset, y: 380 + offset }
                ],
                seats: []
            };

            this.zones.push(newZone);
            this.selectedZoneId = newId;
            this.selectedPointIdx = null;
            this.setTool('select');
            this.render();
            this.syncToStandardTable();
        },

        createManualZone: function() {
            this.createRectangleZone();
        },

        selectZone: function(zoneId) {
            if (this.selectedSeatZoneId && this.selectedSeatZoneId !== zoneId) {
                this.selectedSeatIds = [];
                this.selectedSeatZoneId = null;
            }
            this.selectedZoneId = zoneId;
            this.selectedPointIdx = null;
            this.render();
        },

        duplicateSelectedZone: function() {
            this.hideContextMenu();
            const z = this.getSelectedZone();
            if (!z) return;

            const newId = 'zone_dup_' + Date.now();
            const offset = 25;
            const newPoints = z.points.map(p => ({ x: p.x + offset, y: p.y + offset }));

            const dupZone = {
                id: newId,
                name: `${z.name} (COPIA)`,
                capacity: z.capacity,
                price: z.price,
                capacity_type: z.capacity_type,
                color: z.color,
                label_x: (z.label_x !== undefined && z.label_x !== null) ? (z.label_x + offset) : null,
                label_y: (z.label_y !== undefined && z.label_y !== null) ? (z.label_y + offset) : null,
                presale_enabled: z.presale_enabled,
                presale_discount: z.presale_discount,
                points: newPoints,
                seats: [],
                seat_rows: z.seat_rows || z.rows || null,
                seat_cols: z.seat_cols || z.cols || null,
                rows: z.rows || z.seat_rows || null,
                cols: z.cols || z.seat_cols || null,
                seat_row_type: z.seat_row_type || z.row_type || null,
                seat_col_type: z.seat_col_type || z.col_type || null,
                row_type: z.row_type || z.seat_row_type || null,
                col_type: z.col_type || z.seat_col_type || null
            };

            this.zones.push(dupZone);
            this.selectedZoneId = newId;
            this.selectedPointIdx = null;
            this.render();
            this.syncToStandardTable();
        },

        deleteSelectedZone: function() {
            this.hideContextMenu();
            if (!this.selectedZoneId) return;
            if (this.selectedSeatZoneId === this.selectedZoneId) {
                this.selectedSeatIds = [];
                this.selectedSeatZoneId = null;
            }
            this.zones = this.zones.filter(item => item.id !== this.selectedZoneId);
            this.selectedZoneId = this.zones.length > 0 ? this.zones[0].id : null;
            this.selectedPointIdx = null;
            this.render();
            this.syncToStandardTable();
        },

        clearAllZones: function() {
            if (this.zones.length === 0) return;
            if (confirm('¿Estás seguro de que deseas eliminar todas las zonas del plano?')) {
                this.zones = [];
                this.selectedZoneId = null;
                this.selectedPointIdx = null;
                this.selectedSeatIds = [];
                this.selectedSeatZoneId = null;
                this.buyerPreviewSelectedSeats = [];
                this.render();
                this.syncToStandardTable();
            }
        },

        setZoneNamePreset: function(name) {
            const z = this.getSelectedZone();
            if (!z) return;
            z.name = name;
            const el = document.getElementById('inspectorZoneName');
            if (el) el.value = name;
            this.render();
            this.syncToStandardTable();
        },

        setZonePresetColor: function(hex) {
            const z = this.getSelectedZone();
            if (!z) return;
            z.color = hex;
            const col = document.getElementById('inspectorZoneColor');
            if (col) col.value = hex;
            const hexLbl = document.getElementById('inspectorZoneColorHex');
            if (hexLbl) hexLbl.textContent = hex;
            this.render();
            this.syncToStandardTable();
        },

        getSelectedZone: function() {
            return this.zones.find(z => z.id === this.selectedZoneId);
        },

        onCapacityTypeChange: function() {
            const z = this.getSelectedZone();
            if (!z) return;
            const newType = document.getElementById('inspectorZoneCapacityType').value;
            z.capacity_type = newType;
            z.name = newType;
            const nameEl = document.getElementById('inspectorZoneName');
            if (nameEl) nameEl.value = newType;
            this.render();
            this.syncToStandardTable();
        },

        updateSelectedZoneProps: function(source) {
            const z = this.getSelectedZone();
            if (!z) return;

            const isStage = this.isStageZone(z);

            const nameEl = document.getElementById('inspectorZoneName');
            if (nameEl) {
                z.name = nameEl.value;
            }
            const colorEl = document.getElementById('inspectorZoneColor');
            if (colorEl) {
                z.color = colorEl.value;
            }
            const hexEl = document.getElementById('inspectorZoneColorHex');
            if (hexEl && z.color) {
                hexEl.textContent = z.color;
            }

            if (isStage) {
                z.capacity = 0;
                z.price = 0;
                z.is_stage = true;
                z.is_area = true;
                z.type = 'stage';
                z.capacity_type = 'Escenario';
                z.presale_enabled = false;
                z.presale_discount = 0;
                z.presale_price = 0;
                z.seats = [];
            } else {
                const capTypeEl = document.getElementById('inspectorZoneCapacityType');
                if (capTypeEl) z.capacity_type = capTypeEl.value;
                const priceEl = document.getElementById('inspectorZonePrice');
                if (priceEl && priceEl.value !== '') {
                    z.price = parseFloat(priceEl.value) || 0;
                }
                const capEl = document.getElementById('inspectorZoneCapacity');
                if (capEl && capEl.value !== '') {
                    z.capacity = parseInt(capEl.value) || 0;
                }

                const presaleCheck = document.getElementById('inspectorZonePresaleEnabled');
                const isPresale = presaleCheck ? presaleCheck.checked : false;
                z.presale_enabled = isPresale;

                const discEl = document.getElementById('inspectorZonePresaleDiscount');
                const presaleDisp = document.getElementById('inspectorZonePresalePriceDisplay');

                if (source === 'price' && presaleDisp) {
                    let pPrice = parseFloat(presaleDisp.value);
                    if (isNaN(pPrice) || pPrice < 0) pPrice = 0;
                    z.presale_price = parseFloat(pPrice.toFixed(2));
                    if (z.price > 0) {
                        let disc = ((z.price - pPrice) / z.price) * 100;
                        disc = Math.max(0, Math.min(100, disc));
                        z.presale_discount = parseFloat(disc.toFixed(2));
                        if (discEl) discEl.value = z.presale_discount;
                    } else {
                        z.presale_discount = 0;
                        if (discEl) discEl.value = 0;
                    }
                } else {
                    let disc = discEl ? (parseFloat(discEl.value) || 0) : 20;
                    if (disc < 0) disc = 0;
                    if (disc > 100) disc = 100;
                    z.presale_discount = disc;

                    const pPrice = Math.max(0, z.price * (1 - (z.presale_discount / 100)));
                    z.presale_price = parseFloat(pPrice.toFixed(2));
                    if (presaleDisp) presaleDisp.value = pPrice.toFixed(2);
                }

                const pStartEl = document.getElementById('inspectorZonePresaleStartDate');
                z.presale_start_date = pStartEl && pStartEl.value ? pStartEl.value : null;

                const pEndEl = document.getElementById('inspectorZonePresaleEndDate');
                z.presale_end_date = pEndEl && pEndEl.value ? pEndEl.value : null;

                const presaleGrid = document.getElementById('inspectorPresaleGrid');
                if (presaleGrid) {
                    presaleGrid.style.opacity = isPresale ? '1' : '0.5';
                    presaleGrid.style.pointerEvents = isPresale ? 'auto' : 'none';
                }
            }

            // Actualizar visualmente la tarjeta en la lista sin reconstruir el DOM (evita que el input pierda focus)
            const activeCard = document.querySelector(`.zone-list-card.active`);
            if (activeCard) {
                const titleEl = activeCard.querySelector('strong');
                if (titleEl) titleEl.textContent = z.name || (isStage ? 'ESCENARIO' : '(Sin Nombre)');
                const colorDot = activeCard.querySelector('span[style*="width: 14px"]');
                if (colorDot) {
                    colorDot.style.background = z.color;
                    colorDot.style.boxShadow = `0 0 8px ${z.color}88`;
                }
                const subEl = activeCard.querySelector('span[style*="font-size: 0.7rem"]');
                if (subEl && !isStage) {
                    subEl.textContent = `S/ ${(parseFloat(z.price) || 0).toFixed(2)}`;
                }
            }

            // Actualizar en tiempo real el SVG sin tocar el inspector ni la lista de tarjetas
            this.renderSvgZones();
            this.renderSvgLabels();

            // Si se cambió de color o escala, refrescar handles
            if (this.currentTool === 'select') {
                this.renderSvgHandles();
            }

            // Sincronizar con debounce para no saturar al tipear
            if (this._syncTimeout) clearTimeout(this._syncTimeout);
            this._syncTimeout = setTimeout(() => {
                this.syncToStandardTable();
            }, 300);
        },

        onSeatGenRowTypeChange: function() {
            const rowSelect = document.getElementById('seatGenRowType');
            const colSelect = document.getElementById('seatGenColType');
            if (rowSelect && colSelect && rowSelect.value === 'none') {
                colSelect.value = 'sequential';
            }
            this.updateSeatNomenclaturePreview();
            this.onSeatGenDimensionsChange();
        },

        onSeatGenColTypeChange: function() {
            const rowSelect = document.getElementById('seatGenRowType');
            const colSelect = document.getElementById('seatGenColType');
            if (rowSelect && colSelect && colSelect.value === 'sequential') {
                rowSelect.value = 'none';
            }
            this.updateSeatNomenclaturePreview();
            this.onSeatGenDimensionsChange();
        },

        updateSeatNomenclaturePreview: function() {
            const previewEl = document.getElementById('seatNomenclaturePreview');
            if (!previewEl) return;

            const numRows = parseInt(document.getElementById('seatGenRows')?.value) || 5;
            const numCols = parseInt(document.getElementById('seatGenCols')?.value) || 10;
            const rowType = document.getElementById('seatGenRowType')?.value || 'letters';
            const colType = document.getElementById('seatGenColType')?.value || 'numbers';

            if (rowType === 'none') {
                const total = Math.max(1, numRows * numCols);
                previewEl.textContent = `Solo números sin letras: 1, 2, 3 ... ${total}`;
                return;
            }

            const rowSample = rowType === 'numbers' ? '1' : 'A';
            const colSample = colType === 'letters' ? 'A' : '1';

            if (colType === 'sequential') {
                previewEl.textContent = `Fila ${rowSample} - Correlativo (${rowSample}1, ${rowSample}2...)`;
                return;
            }

            previewEl.textContent = `Fila ${rowSample} - Asiento ${colSample} (${rowSample}-${colSample})`;
        },

        onSeatGenDimensionsChange: function() {
            const numRows = parseInt(document.getElementById('seatGenRows')?.value) || 0;
            const numCols = parseInt(document.getElementById('seatGenCols')?.value) || 0;
            const rowType = document.getElementById('seatGenRowType')?.value || 'letters';
            const colType = document.getElementById('seatGenColType')?.value || 'numbers';
            const autoCap = numRows * numCols;
            
            const z = this.getSelectedZone();
            if (z) {
                z.seat_rows = numRows;
                z.seat_cols = numCols;
                z.rows = numRows;
                z.cols = numCols;
                z.seat_row_type = rowType;
                z.seat_col_type = colType;
                z.row_type = rowType;
                z.col_type = colType;
                if (autoCap > 0) {
                    z.capacity = autoCap;
                }
            }

            const capEl = document.getElementById('inspectorZoneCapacity');
            if (capEl && autoCap > 0) {
                capEl.value = autoCap;
            }

            this.syncToStandardTable();
        },

        generateSeatsForSelectedZone: function() {
            const z = this.getSelectedZone();
            if (!z || !z.points || z.points.length < 3) {
                alert('Selecciona una zona válida en el plano.');
                return;
            }

            const numRows = parseInt(document.getElementById('seatGenRows')?.value) || 5;
            const numCols = parseInt(document.getElementById('seatGenCols')?.value) || 10;
            const rowType = document.getElementById('seatGenRowType')?.value || 'letters';
            const colType = document.getElementById('seatGenColType')?.value || 'numbers';

            const xs = z.points.map(p => p.x);
            const ys = z.points.map(p => p.y);
            const zMinX = Math.min(...xs);
            const zMaxX = Math.max(...xs);
            const zMinY = Math.min(...ys);
            const zMaxY = Math.max(...ys);
            const zW = Math.max(20, zMaxX - zMinX);
            const zH = Math.max(20, zMaxY - zMinY);

            // Margen inteligente según cantidad de filas y columnas para aprovechar el espacio
            let padX = Math.max(20, Math.min(45, Math.round(zW * 0.08)));
            if (numCols >= 16) {
                padX = Math.max(16, Math.min(26, Math.round(zW * 0.04)));
            } else if (numCols >= 10) {
                padX = Math.max(20, Math.min(32, Math.round(zW * 0.06)));
            }

            let padY = Math.max(20, Math.min(42, Math.round(zH * 0.08)));
            if (numRows >= 12) {
                padY = Math.max(16, Math.min(24, Math.round(zH * 0.04)));
            } else if (numRows >= 8) {
                padY = Math.max(18, Math.min(30, Math.round(zH * 0.06)));
            }

            const minX = zMinX + padX;
            const maxX = zMaxX - padX;
            const minY = zMinY + padY;
            const maxY = zMaxY - padY;

            const width = Math.max(20, maxX - minX);
            const height = Math.max(20, maxY - minY);

            const xStep = numCols > 1 ? width / (numCols - 1) : width / 2;
            const yStep = numRows > 1 ? height / (numRows - 1) : height / 2;

            const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            const seats = [];
            let seqCounter = 0;

            for (let r = 0; r < numRows; r++) {
                let rowCode = '', rowTitle = '';
                if (rowType === 'none') {
                    rowCode = '';
                    rowTitle = '';
                } else if (rowType === 'numbers') {
                    rowCode = String(r + 1);
                    rowTitle = `Fila ${r + 1}`;
                } else {
                    rowCode = alphabet[r % alphabet.length];
                    rowTitle = `Fila ${rowCode}`;
                }

                const curY = minY + (r * yStep);

                for (let c = 0; c < numCols; c++) {
                    seqCounter++;
                    let colCode, seatTitle, shortCode, fullLabel, seatId;
                    const curX = minX + (c * xStep);

                    if (rowType === 'none') {
                        if (colType === 'letters') {
                            colCode = alphabet[c % alphabet.length];
                            shortCode = `${r + 1}-${colCode}`;
                            fullLabel = `Fila ${r + 1} - Asiento ${colCode}`;
                            seatId = `${z.id}_${r + 1}_${colCode}`;
                        } else {
                            colCode = String(seqCounter);
                            shortCode = String(seqCounter);
                            fullLabel = `Butaca ${seqCounter}`;
                            seatId = `${z.id}_S${seqCounter}`;
                        }
                    } else if (colType === 'sequential') {
                        colCode = String(seqCounter);
                        shortCode = `${rowCode}-${colCode}`;
                        fullLabel = `${rowTitle} - Asiento ${colCode}`;
                        seatId = `${z.id}_${rowCode}_${colCode}`;
                    } else {
                        if (colType === 'letters') {
                            colCode = alphabet[c % alphabet.length];
                            seatTitle = `Asiento ${colCode}`;
                        } else {
                            colCode = String(c + 1);
                            seatTitle = `Asiento ${colCode}`;
                        }
                        shortCode = `${rowCode}-${colCode}`;
                        fullLabel = `${rowTitle} - ${seatTitle}`;
                        seatId = `${z.id}_${rowCode}_${colCode}`;
                    }

                    seats.push({
                        id: seatId,
                        row: rowCode,
                        col: colCode,
                        number: shortCode,
                        label: fullLabel,
                        display_name: fullLabel,
                        x: Math.round(curX),
                        y: Math.round(curY),
                        status: 'available'
                    });
                }
            }

            z.seats = seats;
            z.subsectors = [];
            this.selectedSeatIds = [];
            this.selectedSeatZoneId = null;
            z.capacity = seats.length;
            z.capacity_type = 'Butacas Numeradas';
            z.seat_rows = numRows;
            z.seat_cols = numCols;
            z.rows = numRows;
            z.cols = numCols;
            z.seat_row_type = rowType;
            z.seat_col_type = colType;
            z.row_type = rowType;
            z.col_type = colType;

            if (!z.name || z.name === 'Zona' || z.name === 'Nueva Zona') {
                z.name = 'Butacas Numeradas';
            }
            
            const nameEl = document.getElementById('inspectorZoneName');
            if (nameEl && (!nameEl.value || nameEl.value === 'Zona' || nameEl.value === 'Nueva Zona')) {
                nameEl.value = z.name;
            }
            const capEl = document.getElementById('inspectorZoneCapacity');
            if (capEl) capEl.value = z.capacity;
            const capTypeEl = document.getElementById('inspectorZoneCapacityType');
            if (capTypeEl) capTypeEl.value = z.capacity_type;
            const badgeEl = document.getElementById('inspectorSeatsBadge');
            if (badgeEl) badgeEl.textContent = `✓ ${seats.length} butacas numeradas activas`;

            const btnRemove = document.getElementById('btnRemoveSeats');
            if (btnRemove) btnRemove.style.display = 'block';

            this.render();
            this.syncToStandardTable();
        },

        clearSeatsForSelectedZone: function() {
            const z = this.getSelectedZone();
            if (!z) return;

            if (!confirm(`¿Deseas quitar todas las butacas numeradas del sector "${z.name}" y dejarlo como aforo general?`)) {
                return;
            }

            z.seats = [];
            z.subsectors = [];
            if (this.selectedSeatZoneId === z.id) {
                this.selectedSeatIds = [];
                this.selectedSeatZoneId = null;
            }
            z.capacity_type = 'General';
            z.seat_rows = null;
            z.seat_cols = null;
            z.rows = null;
            z.cols = null;

            const capTypeEl = document.getElementById('inspectorZoneCapacityType');
            if (capTypeEl) capTypeEl.value = 'General';
            const badgeEl = document.getElementById('inspectorSeatsBadge');
            if (badgeEl) badgeEl.textContent = '';
            const btnRemove = document.getElementById('btnRemoveSeats');
            if (btnRemove) btnRemove.style.display = 'none';

            this.render();
            this.syncToStandardTable();
        },

        validateUnpopulatedSeats: function() {
            // Solo validar butacas interactivas si el modo activo es interactivo
            if (typeof window.currentStep2ZoneMode !== 'undefined' && window.currentStep2ZoneMode !== 'interactive') {
                return true;
            }

            // 1. Validar la zona activa actualmente en el inspector si tiene butacas o si se editaron filas/asientos
            const z = this.getSelectedZone();
            const rowsInput = document.getElementById('seatGenRows');
            const colsInput = document.getElementById('seatGenCols');
            if (z && rowsInput && colsInput) {
                const numRows = parseInt(rowsInput.value) || 0;
                const numCols = parseInt(colsInput.value) || 0;
                const expected = numRows * numCols;
                const actualSeats = Array.isArray(z.seats) ? z.seats.length : 0;
                const isNumbered = (z.capacity_type === 'Butacas Numeradas') || (actualSeats > 0) || (z.name && /butaca/i.test(z.name));

                if (isNumbered && expected > 0 && expected !== actualSeats) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'warning',
                            title: '¡Butacas pendientes de poblar!',
                            html: `Has configurado <b>${numRows} filas × ${numCols} asientos (${expected} butacas)</b> en la zona <b>"${z.name}"</b>, pero actualmente hay <b>${actualSeats} butacas generadas</b>.<br><br><span style="color: #10B981; font-weight: 800;">Por favor presiona el botón "🪑 Poblar Zona con Butacas"</span> para generar los asientos antes de continuar.`,
                            confirmButtonColor: '#10B981',
                            confirmButtonText: 'Entendido',
                            background: '#14141E',
                            color: '#FFFFFF'
                        });
                    } else {
                        alert(`Has configurado ${numRows} filas × ${numCols} asientos (${expected} butacas) en la zona "${z.name}", pero hay ${actualSeats} butacas generadas. Por favor pulsa "Poblar Zona con Butacas" antes de continuar.`);
                    }
                    return false;
                }
            }

            // 2. Validar que ninguna zona de tipo 'Butacas Numeradas' se quede sin butacas o desfasada
            if (Array.isArray(this.zones)) {
                for (let i = 0; i < this.zones.length; i++) {
                    const zone = this.zones[i];
                    const actual = Array.isArray(zone.seats) ? zone.seats.length : 0;
                    const isNumbered = (zone.capacity_type === 'Butacas Numeradas') || (actual > 0);

                    if (isNumbered) {
                        if (actual === 0) {
                            if (typeof Swal !== 'undefined') {
                                Swal.fire({
                                    icon: 'warning',
                                    title: 'Zona sin butacas',
                                    html: `La zona <b>"${zone.name}"</b> está configurada como Butacas Numeradas pero no tiene asientos generados.<br><br>Selecciona la zona en el plano y pulsa <b style="color: #10B981;">"🪑 Poblar Zona con Butacas"</b>.`,
                                    confirmButtonColor: '#10B981',
                                    confirmButtonText: 'Entendido',
                                    background: '#14141E',
                                    color: '#FFFFFF'
                                });
                            } else {
                                alert(`La zona "${zone.name}" no tiene butacas generadas. Por favor pulsa "Poblar Zona con Butacas".`);
                            }
                            return false;
                        }

                        const rows = parseInt(zone.seat_rows || zone.rows) || 0;
                        const cols = parseInt(zone.seat_cols || zone.cols) || 0;
                        if (rows > 0 && cols > 0 && (rows * cols !== actual)) {
                            if (typeof Swal !== 'undefined') {
                                Swal.fire({
                                    icon: 'warning',
                                    title: '¡Butacas pendientes de poblar!',
                                    html: `En la zona <b>"${zone.name}"</b> configuraste <b>${rows} filas × ${cols} asientos (${rows * cols} butacas)</b> pero actualmente hay <b>${actual} butacas generadas</b>.<br><br>Selecciona la zona en el plano y presiona <b style="color: #10B981;">"🪑 Poblar Zona con Butacas"</b> antes de continuar.`,
                                    confirmButtonColor: '#10B981',
                                    confirmButtonText: 'Entendido',
                                    background: '#14141E',
                                    color: '#FFFFFF'
                                });
                            } else {
                                alert(`En la zona "${zone.name}" hay butacas desfasadas. Por favor pulsa "Poblar Zona con Butacas".`);
                            }
                            return false;
                        }
                    }
                }
            }

            return true;
        },

        render: function() {
            this.renderSvgZones();
            this.renderSvgSeats();
            this.renderSvgLabels();
            this.renderSvgHandles();
            this.renderTransformGizmo();
            this.renderInspector();
            this.renderZonesList();
            this.renderPreviewLayer();
            this.updateZoomTransform();
            this.updateSeatSelectionBar();
            this.renderBuyerPreviewOverlay();
        },

        renderSvgZones: function() {
            const group = document.getElementById('svgZonesGroup');
            if (!group) return;
            group.innerHTML = '';

            // Líneas y bordes punteados más finos y elegantes con el zoom
            const strokeW = Math.max(0.4, (1.2 / Math.pow(this.zoom, 1.25))).toFixed(2);
            const selectedStrokeW = Math.max(0.6, (1.6 / Math.pow(this.zoom, 1.25))).toFixed(2);
            const dashLen = Math.max(1.2, (2.6 / Math.pow(this.zoom, 1.25))).toFixed(1);
            const dashGap = Math.max(1.0, (1.8 / Math.pow(this.zoom, 1.25))).toFixed(1);
            const dashArr = `${dashLen} ${dashGap}`;

            this.zones.forEach(z => {
                const isSelected = (z.id === this.selectedZoneId);
                const pointsStr = z.points.map(p => `${p.x},${p.y}`).join(' ');

                const polygon = document.createElementNS('http://www.w3.org/2000/svg', 'polygon');
                polygon.setAttribute('points', pointsStr);
                polygon.setAttribute('fill', z.color);
                polygon.setAttribute('fill-opacity', isSelected ? '0.68' : '0.45');
                polygon.setAttribute('stroke', isSelected ? '#FFFFFF' : z.color);
                polygon.setAttribute('stroke-width', isSelected ? selectedStrokeW : strokeW);
                if (isSelected) {
                    polygon.setAttribute('stroke-dasharray', dashArr);
                }
                polygon.setAttribute('class', `svg-zone-polygon ${isSelected ? 'selected' : ''}`);
                
                polygon.onmousedown = (e) => {
                    if (this.currentTool === 'select_seats' || (e.shiftKey && this.currentTool === 'select')) {
                        return;
                    }
                    e.stopPropagation();
                    if (e.button === 0 && this.currentTool === 'select' && !this.isBuyerPreview) {
                        // Detección directa de vértice al hacer clic sobre el polígono (arrastre a la primera)
                        const coords = this.getSvgCoordinates(e);
                        const hitRadius = Math.max(12, 18 / this.zoom);
                        let vertexIdx = -1;
                        if (Array.isArray(z.points)) {
                            for (let i = 0; i < z.points.length; i++) {
                                if (Math.hypot(coords.x - z.points[i].x, coords.y - z.points[i].y) <= hitRadius) {
                                    vertexIdx = i;
                                    break;
                                }
                            }
                        }

                        if (vertexIdx !== -1) {
                            this.selectZone(z.id);
                            this.selectedPointIdx = vertexIdx;
                            this.render();
                            this.startHandleDrag(e, z.id, vertexIdx);
                            return;
                        }

                        this.selectZone(z.id);
                        this.startZoneDrag(e, z);
                    }
                };

                polygon.oncontextmenu = (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    this.showContextMenu(e, z.id);
                };

                group.appendChild(polygon);
            });
        },

        startZoneDrag: function(e, zone) {
            this.isDraggingZone = true;
            const startCoords = this.getSvgCoordinates(e);
            this.dragZoneInfo = {
                id: zone.id,
                startX: startCoords.x,
                startY: startCoords.y,
                origPoints: zone.points.map(p => ({ x: p.x, y: p.y })),
                origSeats: Array.isArray(zone.seats) ? zone.seats.map(s => ({ ...s })) : [],
                origLabelX: (zone.label_x !== undefined && zone.label_x !== null) ? zone.label_x : null,
                origLabelY: (zone.label_y !== undefined && zone.label_y !== null) ? zone.label_y : null
            };

            const onMouseMove = (ev) => {
                if (!this.isDraggingZone || !this.dragZoneInfo) return;
                const currentCoords = this.getSvgCoordinates(ev);
                let dx = Math.round(currentCoords.x - this.dragZoneInfo.startX);
                let dy = Math.round(currentCoords.y - this.dragZoneInfo.startY);

                const currentZ = this.zones.find(item => item.id === this.dragZoneInfo.id);
                if (!currentZ) return;

                // Imán inteligente al mover la zona entera respecto a otros cuadros
                const origXs = this.dragZoneInfo.origPoints.map(p => p.x);
                const origYs = this.dragZoneInfo.origPoints.map(p => p.y);
                const origMinX = Math.min(...origXs);
                const origMaxX = Math.max(...origXs);
                const origMinY = Math.min(...origYs);
                const origMaxY = Math.max(...origYs);
                const origCx = (origMinX + origMaxX) / 2;
                const origCy = (origMinY + origMaxY) / 2;

                const curMinX = origMinX + dx;
                const curMaxX = origMaxX + dx;
                const curMinY = origMinY + dy;
                const curMaxY = origMaxY + dy;
                const curCx = origCx + dx;
                const curCy = origCy + dy;

                const snapThreshold = Math.max(5, (7 / this.zoom));
                let snapDeltaX = 0;
                let minDiffX = snapThreshold;
                let guideX = null;

                let snapDeltaY = 0;
                let minDiffY = snapThreshold;
                let guideY = null;

                this.zones.forEach(oz => {
                    if (oz.id === currentZ.id || !Array.isArray(oz.points) || oz.points.length < 3) return;
                    const oXs = oz.points.map(p => p.x);
                    const oYs = oz.points.map(p => p.y);
                    const oMinX = Math.min(...oXs);
                    const oMaxX = Math.max(...oXs);
                    const oMinY = Math.min(...oYs);
                    const oMaxY = Math.max(...oYs);
                    const oCx = (oMinX + oMaxX) / 2;
                    const oCy = (oMinY + oMaxY) / 2;

                    const xTests = [
                        { cur: curMinX, target: oMinX },
                        { cur: curMinX, target: oMaxX },
                        { cur: curMaxX, target: oMinX },
                        { cur: curMaxX, target: oMaxX },
                        { cur: curCx, target: oCx }
                    ];

                    xTests.forEach(t => {
                        const d = Math.abs(t.cur - t.target);
                        if (d < minDiffX) {
                            minDiffX = d;
                            snapDeltaX = Math.round(t.target - t.cur);
                            guideX = { type: 'vertical', x: t.target, y1: Math.min(curMinY, oMinY) - 20, y2: Math.max(curMaxY, oMaxY) + 20, targetX: t.target, targetY: oCy };
                        }
                    });

                    const yTests = [
                        { cur: curMinY, target: oMinY },
                        { cur: curMinY, target: oMaxY },
                        { cur: curMaxY, target: oMinY },
                        { cur: curMaxY, target: oMaxY },
                        { cur: curCy, target: oCy }
                    ];

                    yTests.forEach(t => {
                        const d = Math.abs(t.cur - t.target);
                        if (d < minDiffY) {
                            minDiffY = d;
                            snapDeltaY = Math.round(t.target - t.cur);
                            guideY = { type: 'horizontal', y: t.target, x1: Math.min(curMinX, oMinX) - 20, x2: Math.max(curMaxX, oMaxX) + 20, targetX: oCx, targetY: t.target };
                        }
                    });
                });

                dx += snapDeltaX;
                dy += snapDeltaY;

                const zoneGuides = [];
                if (guideX) zoneGuides.push(guideX);
                if (guideY) zoneGuides.push(guideY);
                this.renderSnapGuides(zoneGuides);

                currentZ.points = this.dragZoneInfo.origPoints.map(p => ({
                    x: p.x + dx,
                    y: p.y + dy
                }));

                if (Array.isArray(currentZ.seats) && currentZ.seats.length > 0) {
                    currentZ.seats = this.dragZoneInfo.origSeats.map(s => ({
                        ...s,
                        x: s.x + dx,
                        y: s.y + dy
                    }));
                }

                if (this.dragZoneInfo.origLabelX !== null && this.dragZoneInfo.origLabelY !== null) {
                    currentZ.label_x = this.dragZoneInfo.origLabelX + dx;
                    currentZ.label_y = this.dragZoneInfo.origLabelY + dy;
                }

                this.renderSvgZones();
                this.renderSvgSeats();
                this.renderSvgLabels();
                this.renderSvgHandles();
                this.renderTransformGizmo();
            };

            const onMouseUp = () => {
                this.isDraggingZone = false;
                this.dragZoneInfo = null;
                this.clearSnapGuides();
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
                this.syncToStandardTable();
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        renderSvgSeats: function() {
            const group = document.getElementById('svgSeatsGroup');
            if (!group) return;
            group.innerHTML = '';

            // Asegurar que las butacas existentes respeten un margen holgado respecto a los bordes de la zona
            this.zones.forEach(z => {
                if (Array.isArray(z.seats) && z.seats.length > 0 && Array.isArray(z.points) && z.points.length >= 3) {
                    const zXs = z.points.map(p => p.x);
                    const zYs = z.points.map(p => p.y);
                    const zMinX = Math.min(...zXs);
                    const zMaxX = Math.max(...zXs);
                    const zMinY = Math.min(...zYs);
                    const zMaxY = Math.max(...zYs);
                    const zW = Math.max(10, zMaxX - zMinX);
                    const zH = Math.max(10, zMaxY - zMinY);

                    const sXs = z.seats.map(s => s.x);
                    const sYs = z.seats.map(s => s.y);
                    const sMinX = Math.min(...sXs);
                    const sMaxX = Math.max(...sXs);
                    const sMinY = Math.min(...sYs);
                    const sMaxY = Math.max(...sYs);

                    const padL = sMinX - zMinX;
                    const padR = zMaxX - sMaxX;
                    const padT = sMinY - zMinY;
                    const padB = zMaxY - sMaxY;

                    const sCols = parseInt(z.seat_cols || z.cols) || (Array.isArray(z.seats) ? Math.max(1, new Set(z.seats.map(s => Math.round(s.x || 0))).size) : 10);
                    const sRows = parseInt(z.seat_rows || z.rows) || (Array.isArray(z.seats) ? Math.max(1, new Set(z.seats.map(s => Math.round(s.y || 0))).size) : 5);

                    const desiredPadX = Math.max(12, Math.min(28, Math.round(zW * 0.05)));
                    const desiredPadY = Math.max(10, Math.min(26, Math.round(zH * 0.12)));

                    const minAllowedPadX = 10;
                    const minAllowedPadY = 8;
                    if (padL < minAllowedPadX || padR < minAllowedPadX || padT < minAllowedPadY || padB < minAllowedPadY) {
                        const sW = Math.max(1, sMaxX - sMinX);
                        const sH = Math.max(1, sMaxY - sMinY);
                        const targetMinX = zMinX + desiredPadX;
                        const targetMaxX = zMaxX - desiredPadX;
                        const targetMinY = zMinY + desiredPadY;
                        const targetMaxY = zMaxY - desiredPadY;
                        const targetW = Math.max(10, targetMaxX - targetMinX);
                        const targetH = Math.max(10, targetMaxY - targetMinY);

                        z.seats.forEach(s => {
                            const normX = (s.x - sMinX) / sW;
                            const normY = (s.y - sMinY) / sH;
                            s.x = Math.round(targetMinX + normX * targetW);
                            s.y = Math.round(targetMinY + normY * targetH);
                        });
                    }
                }
            });

            this.zones.forEach(z => {
                if (Array.isArray(z.seats) && z.seats.length > 0) {
                    // Calcular separación dinámica por zona garantizando siempre separación sin traslape
                    let minStep = 32;
                    if (z.seats.length >= 2) {
                        let dMin = Infinity;
                        const sampleLimit = Math.min(z.seats.length, 80);
                        for (let i = 0; i < sampleLimit; i++) {
                            for (let j = i + 1; j < Math.min(sampleLimit, i + 25); j++) {
                                const dist = Math.hypot(z.seats[i].x - z.seats[j].x, z.seats[i].y - z.seats[j].y);
                                if (dist > 4 && dist < dMin) dMin = dist;
                            }
                        }
                        if (dMin < Infinity) minStep = dMin;
                    }

                    // Garantizar SIEMPRE una separación visible entre butacas adyacentes (al menos 3 a 5px libres)
                    const maxAllowedSide = Math.max(10, Math.floor(minStep - 4));
                    const idealSide = Math.round(minStep * 0.74);
                    const seatSize = Math.max(10, Math.min(46, Math.min(idealSide, maxAllowedSide)));
                    const halfSize = seatSize / 2;
                    const cornerRadius = Math.max(2, Math.min(6, Math.round(seatSize * 0.16)));
                    const strokeW = seatSize < 20 ? 0.9 : 1.3;

                    z.seats.forEach((s, sIdx) => {
                        const seatId = s.id || `${z.id}_idx_${sIdx}`;
                        if (!s.id) s.id = seatId;

                        const subObj = (s.subsector_id && Array.isArray(z.subsectors))
                            ? z.subsectors.find(sb => sb.id === s.subsector_id)
                            : null;
                        const effectiveZoneName = subObj ? subObj.name : (s.subsector_name || z.name);
                        const baseSeatColor = subObj ? (subObj.color || z.color) : (s.subsector_color || z.color || '#2563EB');
                        const effectivePrice = subObj && subObj.price !== undefined && subObj.price !== null
                            ? (parseFloat(subObj.price) || 0)
                            : (parseFloat(z.price) || 0);

                        const isSeatSelected = !this.isBuyerPreview && this.selectedSeatZoneId === z.id && this.selectedSeatIds.includes(seatId);
                        const isBuyerSeatSelected = this.isBuyerPreview && this.buyerPreviewSelectedSeats.some(bs => bs.zoneId === z.id && bs.seatId === seatId);

                        const seatG = document.createElementNS('http://www.w3.org/2000/svg', 'g');
                        seatG.setAttribute('class', 'svg-seat-item');
                        seatG.setAttribute('data-zone-id', z.id);
                        seatG.setAttribute('data-seat-id', seatId);
                        seatG.style.cursor = 'pointer';

                        if (isSeatSelected) {
                            const selRing = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
                            selRing.setAttribute('x', s.x - halfSize - 2.5);
                            selRing.setAttribute('y', s.y - halfSize - 2.5);
                            selRing.setAttribute('width', seatSize + 5);
                            selRing.setAttribute('height', seatSize + 5);
                            selRing.setAttribute('rx', cornerRadius + 2);
                            selRing.setAttribute('ry', cornerRadius + 2);
                            selRing.setAttribute('fill', 'none');
                            selRing.setAttribute('stroke', '#00F0FF');
                            selRing.setAttribute('stroke-width', '2');
                            selRing.setAttribute('stroke-dasharray', '3 2');
                            seatG.appendChild(selRing);
                        }

                        const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
                        rect.setAttribute('x', s.x - halfSize);
                        rect.setAttribute('y', s.y - halfSize);
                        rect.setAttribute('width', seatSize);
                        rect.setAttribute('height', seatSize);
                        rect.setAttribute('rx', cornerRadius);
                        rect.setAttribute('ry', cornerRadius);
                        rect.setAttribute('fill', isBuyerSeatSelected ? '#FF5500' : baseSeatColor);
                        rect.setAttribute('stroke', isSeatSelected ? '#00F0FF' : (isBuyerSeatSelected ? '#FFFFFF' : '#FFFFFF'));
                        rect.setAttribute('stroke-width', isSeatSelected ? Math.max(2, strokeW + 0.8) : strokeW);

                        let displayNum = '';
                        if (s.row !== undefined && s.row !== null && s.row !== '' &&
                            s.col !== undefined && s.col !== null && s.col !== '') {
                            const rStr = String(s.row).trim();
                            const cStr = String(s.col).trim();
                            if (isNaN(rStr) || isNaN(cStr)) {
                                displayNum = `${rStr}${cStr}`;
                            } else {
                                displayNum = `${rStr}-${cStr}`;
                            }
                        } else if (s.number && String(s.number).includes('-')) {
                            const p = String(s.number).split('-');
                            if (isNaN(p[0]) || isNaN(p[1])) {
                                displayNum = p.join('');
                            } else {
                                displayNum = String(s.number);
                            }
                        } else if (s.number) {
                            displayNum = String(s.number);
                        } else if (s.col !== undefined && s.col !== null && s.col !== '') {
                            displayNum = String(s.col);
                        } else {
                            displayNum = String(sIdx + 1);
                        }

                        const title = document.createElementNS('http://www.w3.org/2000/svg', 'title');
                        title.textContent = `${effectiveZoneName} - Butaca ${displayNum} (S/ ${effectivePrice.toFixed(2)})`;
                        rect.appendChild(title);
                        seatG.appendChild(rect);

                        if (!this.isBuyerPreview) {
                            seatG.onmousedown = (e) => {
                                if (this.currentTool === 'polygon' || this.currentTool === 'rect') return;
                                if (e.button === 0) {
                                    e.stopPropagation();
                                    this.hideContextMenu();
                                    this.hideSeatContextMenu();
                                    this.toggleSeatSelection(z.id, seatId);
                                }
                            };
                            seatG.oncontextmenu = (e) => {
                                e.preventDefault();
                                e.stopPropagation();
                                this.hideContextMenu();
                                this.showSeatContextMenu(e, z.id, seatId);
                            };
                        } else {
                            seatG.onmouseenter = (e) => {
                                const tt = document.getElementById('editorBuyerTooltip');
                                const ttTitle = document.getElementById('editorBuyerTooltipTitle');
                                const ttPrice = document.getElementById('editorBuyerTooltipPrice');
                                const ttHint = document.getElementById('editorBuyerTooltipHint');
                                if (tt) {
                                    if (ttTitle) ttTitle.textContent = `${effectiveZoneName} (Butaca ${displayNum})`;
                                    if (ttPrice) ttPrice.textContent = `S/ ${effectivePrice.toFixed(2)}`;
                                    if (ttHint) ttHint.textContent = isBuyerSeatSelected ? '🔄 Clic para desmarcar' : '👉 Clic para seleccionar';
                                    tt.style.display = 'block';
                                    this.updateBuyerPreviewTooltipPos(e);
                                }
                            };
                            seatG.onmousemove = (e) => this.updateBuyerPreviewTooltipPos(e);
                            seatG.onmouseleave = () => {
                                const tt = document.getElementById('editorBuyerTooltip');
                                if (tt) tt.style.display = 'none';
                            };
                            seatG.onclick = (e) => {
                                e.stopPropagation();
                                this.toggleBuyerPreviewSeat(z.id, seatId, effectiveZoneName, displayNum, effectivePrice, baseSeatColor);
                            };
                        }

                        let seatFontSize = Math.max(6, Math.min(14, Math.round(seatSize * 0.44)));
                        let letterSpacing = '-0.2px';
                        if (displayNum.length >= 4) {
                            seatFontSize = Math.max(5.5, Math.min(9, Math.round(seatSize * 0.28)));
                            letterSpacing = '-0.6px';
                        } else if (displayNum.length === 3) {
                            seatFontSize = Math.max(5.8, Math.min(11, Math.round(seatSize * 0.34)));
                            letterSpacing = '-0.5px';
                        } else if (displayNum.length === 2) {
                            seatFontSize = Math.max(6.5, Math.min(13, Math.round(seatSize * 0.40)));
                            letterSpacing = '-0.3px';
                        } else {
                            seatFontSize = Math.max(7, Math.min(15, Math.round(seatSize * 0.48)));
                            letterSpacing = '0px';
                        }

                        if (seatSize >= 9) {
                            const txt = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                            txt.setAttribute('x', s.x);
                            txt.setAttribute('y', s.y);
                            txt.setAttribute('text-anchor', 'middle');
                            txt.setAttribute('dominant-baseline', 'central');
                            txt.setAttribute('fill', '#FFFFFF');
                            txt.setAttribute('font-size', seatFontSize);
                            txt.setAttribute('letter-spacing', letterSpacing);
                            txt.setAttribute('font-weight', '900');
                            txt.setAttribute('font-family', 'sans-serif');
                            txt.setAttribute('pointer-events', 'none');
                            txt.textContent = displayNum;
                            seatG.appendChild(txt);
                        }

                        group.appendChild(seatG);
                    });
                }
            });
        },

        renderSvgLabels: function() {
            const group = document.getElementById('svgLabelsGroup');
            if (!group) return;
            group.innerHTML = '';

            this.zones.forEach(z => {
                if (!z.points || z.points.length === 0) return;

                const xs = z.points.map(p => p.x);
                const ys = z.points.map(p => p.y);
                const autoCenterX = xs.reduce((a, b) => a + b, 0) / xs.length;
                let autoCenterY = ys.reduce((a, b) => a + b, 0) / ys.length;

                const hasSeats = Array.isArray(z.seats) && z.seats.length > 0;
                const isStage = this.isStageZone(z);
                const isSelected = (z.id === this.selectedZoneId);

                // Si tiene butacas numeradas y no se ha movido manualmente, colocar arriba para no tapar los asientos
                if (hasSeats) {
                    const zMinY = Math.min(...ys);
                    autoCenterY = (zMinY >= 38) ? (zMinY - 20) : Math.max(16, zMinY + 16);
                }

                const labelX = (z.label_x !== undefined && z.label_x !== null && !isNaN(parseFloat(z.label_x)))
                    ? parseFloat(z.label_x)
                    : Math.round(autoCenterX);
                const labelY = (z.label_y !== undefined && z.label_y !== null && !isNaN(parseFloat(z.label_y)))
                    ? parseFloat(z.label_y)
                    : Math.round(autoCenterY);

                const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
                g.setAttribute('transform', `translate(${labelX}, ${labelY})`);
                g.setAttribute('class', `svg-zone-label-badge ${isSelected ? 'selected' : ''}`);
                g.style.pointerEvents = 'all';
                g.style.cursor = 'grab';
                g.title = 'Arrastra esta etiqueta para reubicarla libremente donde no tape las butacas';

                g.onmousedown = (e) => {
                    e.stopPropagation();
                    if (e.button === 0 && this.currentTool === 'select') {
                        this.selectZone(z.id);
                        this.startLabelDrag(e, z);
                    }
                };

                const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
                rect.setAttribute('x', hasSeats ? '-65' : '-70');
                rect.setAttribute('y', hasSeats ? '-13' : '-16');
                rect.setAttribute('width', hasSeats ? '130' : '140');
                rect.setAttribute('height', hasSeats ? '26' : '32');
                rect.setAttribute('rx', '8');
                rect.setAttribute('fill', 'rgba(15, 23, 42, 0.94)');
                rect.setAttribute('stroke', isSelected ? '#38BDF8' : z.color);
                rect.setAttribute('stroke-width', isSelected ? (2.2 / Math.sqrt(this.zoom)).toFixed(2) : (1.5 / Math.sqrt(this.zoom)).toFixed(2));
                if (isSelected) {
                    rect.setAttribute('stroke-dasharray', `${(3 / this.zoom).toFixed(1)} ${(2 / this.zoom).toFixed(1)}`);
                }
                rect.setAttribute('filter', 'url(#labelShadow)');
                g.appendChild(rect);

                if (isSelected) {
                    const dragIcon = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                    dragIcon.setAttribute('x', hasSeats ? '-57' : '-62');
                    dragIcon.setAttribute('y', '3');
                    dragIcon.setAttribute('fill', '#38BDF8');
                    dragIcon.setAttribute('font-size', '10');
                    dragIcon.setAttribute('font-weight', '900');
                    dragIcon.setAttribute('pointer-events', 'none');
                    dragIcon.textContent = '⠿';
                    g.appendChild(dragIcon);
                }

                const textName = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                textName.setAttribute('x', isSelected ? '4' : '0');
                textName.setAttribute('y', isStage ? '4' : (hasSeats ? '-1' : '-3'));
                textName.setAttribute('text-anchor', 'middle');
                textName.setAttribute('fill', '#FFFFFF');
                textName.setAttribute('font-size', isStage ? '11.5' : (hasSeats ? '10' : '10.5'));
                textName.setAttribute('font-weight', '900');
                textName.setAttribute('font-family', 'sans-serif');
                textName.setAttribute('pointer-events', 'none');
                textName.textContent = z.name.length > 16 ? (z.name.slice(0, 14) + '..') : z.name;
                g.appendChild(textName);

                if (!isStage) {
                    const hasSubs = Array.isArray(z.subsectors) && z.subsectors.length > 0 && hasSeats;
                    const textPrice = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                    textPrice.setAttribute('x', isSelected ? '4' : '0');
                    textPrice.setAttribute('y', hasSeats ? '9' : '10');
                    textPrice.setAttribute('text-anchor', 'middle');
                    textPrice.setAttribute('fill', hasSubs ? '#F472B6' : '#10B981');
                    textPrice.setAttribute('font-size', hasSeats ? '8.5' : '9');
                    textPrice.setAttribute('font-weight', '800');
                    textPrice.setAttribute('font-family', 'sans-serif');
                    textPrice.setAttribute('pointer-events', 'none');
                    textPrice.textContent = hasSubs
                        ? `${z.subsectors.length} subsector${z.subsectors.length > 1 ? 'es' : ''}`
                        : (z.price > 0 ? `S/ ${(parseFloat(z.price) || 0).toFixed(2)}` : `${z.capacity_type || 'General'}`);
                    g.appendChild(textPrice);
                }

                group.appendChild(g);
            });
        },

        startLabelDrag: function(e, zone) {
            this.isDraggingLabel = true;
            const startCoords = this.getSvgCoordinates(e);

            const xs = zone.points.map(p => p.x);
            const ys = zone.points.map(p => p.y);
            const autoX = xs.reduce((a, b) => a + b, 0) / xs.length;
            let autoY = ys.reduce((a, b) => a + b, 0) / ys.length;
            if (Array.isArray(zone.seats) && zone.seats.length > 0) {
                const zMinY = Math.min(...ys);
                autoY = (zMinY >= 38) ? (zMinY - 20) : Math.max(16, zMinY + 16);
            }

            const origX = (zone.label_x !== undefined && zone.label_x !== null) ? zone.label_x : Math.round(autoX);
            const origY = (zone.label_y !== undefined && zone.label_y !== null) ? zone.label_y : Math.round(autoY);

            const viewport = document.getElementById('seatMapViewport');
            if (viewport) viewport.style.cursor = 'grabbing';

            const onMouseMove = (ev) => {
                if (!this.isDraggingLabel) return;
                const curCoords = this.getSvgCoordinates(ev);
                const dx = Math.round(curCoords.x - startCoords.x);
                const dy = Math.round(curCoords.y - startCoords.y);

                zone.label_x = origX + dx;
                zone.label_y = origY + dy;

                this.renderSvgLabels();
            };

            const onMouseUp = () => {
                this.isDraggingLabel = false;
                if (viewport) viewport.style.cursor = 'default';
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
                this.syncToStandardTable();
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        resetLabelPosition: function(zoneId) {
            const z = zoneId ? this.zones.find(item => item.id === zoneId) : this.getSelectedZone();
            if (!z) return;
            z.label_x = null;
            z.label_y = null;
            this.renderSvgLabels();
            this.syncToStandardTable();
        },

        renderSvgHandles: function() {
            const group = document.getElementById('svgHandlesGroup');
            if (!group) return;
            group.innerHTML = '';

            const selectedZone = this.getSelectedZone();
            if (!selectedZone || this.currentTool !== 'select' || this.isBuyerPreview || !Array.isArray(selectedZone.points) || selectedZone.points.length === 0) return;

            const n = selectedZone.points.length;
            const edgeHitWidth = Math.max(12, 18 / this.zoom);

            // 1. Trazar líneas hitbox invisibles sobre los bordes punteados para permitir doble clic y agregar puntos
            for (let i = 0; i < n; i++) {
                const p1 = selectedZone.points[i];
                const p2 = selectedZone.points[(i + 1) % n];

                const edgeLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                edgeLine.setAttribute('x1', p1.x);
                edgeLine.setAttribute('y1', p1.y);
                edgeLine.setAttribute('x2', p2.x);
                edgeLine.setAttribute('y2', p2.y);
                edgeLine.setAttribute('stroke', 'transparent');
                edgeLine.setAttribute('stroke-width', edgeHitWidth.toFixed(2));
                edgeLine.setAttribute('stroke-linecap', 'round');
                edgeLine.style.cursor = 'copy';
                edgeLine.title = 'Doble clic en la línea punteada para agregar un nuevo punto aquí';

                edgeLine.ondblclick = (e) => {
                    e.stopPropagation();
                    e.preventDefault();
                    const coords = this.getSvgCoordinates(e);
                    this.addPointToZoneAt(selectedZone, coords.x, coords.y, i);
                };

                group.appendChild(edgeLine);
            }

            // 2. Vértices ultra-finos que se escalan más pequeños y elegantes con el zoom
            const handleRadius = Math.max(1.2, (2.8 / Math.pow(this.zoom, 1.25)));
            const strokeWidth = Math.max(0.4, (0.75 / Math.pow(this.zoom, 1.25)));
            const hitRadius = Math.max(12, (18 / this.zoom));

            selectedZone.points.forEach((p, idx) => {
                const isPointActive = (this.selectedPointIdx === idx);

                const handleG = document.createElementNS('http://www.w3.org/2000/svg', 'g');
                handleG.setAttribute('data-point-idx', idx);
                handleG.style.cursor = 'pointer';

                // Hitbox invisible amplio para que el clic / arrastre no falle nunca a la primera
                const hitCircle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                hitCircle.setAttribute('cx', p.x);
                hitCircle.setAttribute('cy', p.y);
                hitCircle.setAttribute('r', hitRadius.toFixed(2));
                hitCircle.setAttribute('fill', 'transparent');
                hitCircle.setAttribute('class', 'handle-hit-circle');
                handleG.appendChild(hitCircle);

                // Halo exterior verde esmeralda para el punto seleccionado
                const glowCircle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                glowCircle.setAttribute('cx', p.x);
                glowCircle.setAttribute('cy', p.y);
                glowCircle.setAttribute('r', (handleRadius * 1.8).toFixed(2));
                glowCircle.setAttribute('fill', 'rgba(16, 185, 129, 0.28)');
                glowCircle.setAttribute('stroke', '#10B981');
                glowCircle.setAttribute('stroke-width', Math.max(0.6, (1.0 / this.zoom)).toFixed(2));
                glowCircle.setAttribute('stroke-dasharray', `${Math.max(1.2, 2.0 / this.zoom).toFixed(1)} ${Math.max(1.0, 1.5 / this.zoom).toFixed(1)}`);
                glowCircle.setAttribute('class', 'handle-glow-circle');
                glowCircle.style.display = isPointActive ? 'block' : 'none';
                handleG.appendChild(glowCircle);

                // Círculo visual principal
                const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                circle.setAttribute('cx', p.x);
                circle.setAttribute('cy', p.y);
                circle.setAttribute('r', isPointActive ? (handleRadius * 1.3).toFixed(2) : handleRadius.toFixed(2));
                circle.setAttribute('fill', isPointActive ? '#10B981' : '#FF5500');
                circle.setAttribute('stroke', '#FFFFFF');
                circle.setAttribute('stroke-width', strokeWidth.toFixed(2));
                circle.setAttribute('class', `svg-handle-circle ${isPointActive ? 'active-point' : ''}`);
                handleG.appendChild(circle);

                handleG.title = isPointActive 
                    ? `Punto #${idx + 1} activo. Mantén el clic y arrastra para mover (con imán) o pulsa Supr para eliminar` 
                    : `Haz clic y arrastra directamente para ubicar este punto`;

                handleG.onclick = (e) => {
                    e.stopPropagation();
                    this.selectedPointIdx = idx;
                };

                // Arrastre inmediato a la primera manteniendo el clic
                handleG.onmousedown = (e) => {
                    e.stopPropagation();
                    e.preventDefault();
                    if (e.button === 0) {
                        this.selectedPointIdx = idx;
                        this.highlightHandle(idx);
                        this.startHandleDrag(e, selectedZone.id, idx);
                    }
                };

                // Clic derecho en el handle -> eliminar directamente como atajo
                handleG.oncontextmenu = (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    this.selectedPointIdx = idx;
                    this.deleteSelectedPoint();
                };

                group.appendChild(handleG);
            });
        },

        startHandleDrag: function(e, zoneId, pointIdx) {
            this.isDraggingHandle = true;
            this.draggingHandle = { zoneId: zoneId, pointIdx: pointIdx };
            this.selectedPointIdx = pointIdx;

            const viewport = document.getElementById('seatMapViewport');
            if (viewport) viewport.style.cursor = 'crosshair';

            const onMouseMove = (ev) => {
                if (!this.isDraggingHandle || !this.draggingHandle) return;
                const rawCoords = this.getSvgCoordinates(ev);
                const z = this.zones.find(item => item.id === this.draggingHandle.zoneId);
                if (!z || !Array.isArray(z.points) || !z.points[this.draggingHandle.pointIdx]) return;

                // Aplicar imán inteligente (magnet snap) contra otros puntos y cajas
                const snapped = this.calculateMagnetSnap(rawCoords.x, rawCoords.y, z.id, this.draggingHandle.pointIdx);
                z.points[this.draggingHandle.pointIdx].x = snapped.x;
                z.points[this.draggingHandle.pointIdx].y = snapped.y;

                this.renderSvgZones();
                this.renderSvgHandlesFast();
                this.renderTransformGizmo();
                this.renderSnapGuides(snapped.guides);
            };

            const onMouseUp = () => {
                this.isDraggingHandle = false;
                this.draggingHandle = null;
                if (viewport) viewport.style.cursor = 'default';
                this.clearSnapGuides();
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
                this.render();
                this.syncToStandardTable();
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        highlightHandle: function(activeIdx) {
            const group = document.getElementById('svgHandlesGroup');
            if (!group) return;
            const handleGroups = group.querySelectorAll('g');
            handleGroups.forEach((g, idx) => {
                const isCurrent = (idx === activeIdx);
                const circle = g.querySelector('.svg-handle-circle');
                const glow = g.querySelector('.handle-glow-circle');
                if (circle) {
                    circle.setAttribute('fill', isCurrent ? '#10B981' : '#FF5500');
                    if (isCurrent) circle.classList.add('active-point');
                    else circle.classList.remove('active-point');
                }
                if (glow) {
                    glow.style.display = isCurrent ? 'block' : 'none';
                }
            });
        },

        renderSvgHandlesFast: function() {
            const group = document.getElementById('svgHandlesGroup');
            if (!group) return;
            const selectedZone = this.getSelectedZone();
            if (!selectedZone || !Array.isArray(selectedZone.points)) return;

            const n = selectedZone.points.length;
            const lines = group.querySelectorAll('line');
            for (let i = 0; i < n && i < lines.length; i++) {
                const p1 = selectedZone.points[i];
                const p2 = selectedZone.points[(i + 1) % n];
                lines[i].setAttribute('x1', p1.x);
                lines[i].setAttribute('y1', p1.y);
                lines[i].setAttribute('x2', p2.x);
                lines[i].setAttribute('y2', p2.y);
            }

            const handleGroups = group.querySelectorAll('g');
            for (let i = 0; i < n && i < handleGroups.length; i++) {
                const p = selectedZone.points[i];
                const circles = handleGroups[i].querySelectorAll('circle');
                circles.forEach(c => {
                    c.setAttribute('cx', p.x);
                    c.setAttribute('cy', p.y);
                });
            }
        },

        calculateMagnetSnap: function(rawX, rawY, currentZoneId, currentPointIdx) {
            const snapThreshold = Math.max(6, (8 / this.zoom));
            let bestSnapX = null;
            let minDiffX = snapThreshold;
            let snapSourceX = null;

            let bestSnapY = null;
            let minDiffY = snapThreshold;
            let snapSourceY = null;

            this.zones.forEach(z => {
                if (!Array.isArray(z.points) || z.points.length === 0) return;
                const isCurrentZone = (z.id === currentZoneId);

                // 1. Alinear con los vértices de esta zona o de otras zonas
                z.points.forEach((p, pIdx) => {
                    if (isCurrentZone && pIdx === currentPointIdx) return; // No auto-alinear consigo mismo

                    const dx = Math.abs(rawX - p.x);
                    if (dx <= minDiffX) {
                        minDiffX = dx;
                        bestSnapX = p.x;
                        snapSourceX = { x: p.x, y: p.y, label: z.name };
                    }

                    const dy = Math.abs(rawY - p.y);
                    if (dy <= minDiffY) {
                        minDiffY = dy;
                        bestSnapY = p.y;
                        snapSourceY = { x: p.x, y: p.y, label: z.name };
                    }
                });

                // 2. Alinear con los bordes del cuadro de otras zonas
                if (!isCurrentZone && z.points.length >= 3) {
                    const xs = z.points.map(p => p.x);
                    const ys = z.points.map(p => p.y);
                    const minX = Math.min(...xs);
                    const maxX = Math.max(...xs);
                    const minY = Math.min(...ys);
                    const maxY = Math.max(...ys);

                    [minX, maxX].forEach(edgeX => {
                        const dx = Math.abs(rawX - edgeX);
                        if (dx <= minDiffX) {
                            minDiffX = dx;
                            bestSnapX = edgeX;
                            snapSourceX = { x: edgeX, y: rawY, label: z.name };
                        }
                    });

                    [minY, maxY].forEach(edgeY => {
                        const dy = Math.abs(rawY - edgeY);
                        if (dy <= minDiffY) {
                            minDiffY = dy;
                            bestSnapY = edgeY;
                            snapSourceY = { x: rawX, y: edgeY, label: z.name };
                        }
                    });
                }
            });

            const finalX = (bestSnapX !== null) ? bestSnapX : Math.round(rawX);
            const finalY = (bestSnapY !== null) ? bestSnapY : Math.round(rawY);

            const guides = [];
            if (bestSnapX !== null && snapSourceX) {
                guides.push({
                    type: 'vertical',
                    x: bestSnapX,
                    y1: Math.min(finalY, snapSourceX.y) - 30,
                    y2: Math.max(finalY, snapSourceX.y) + 30,
                    targetX: snapSourceX.x,
                    targetY: snapSourceX.y
                });
            }

            if (bestSnapY !== null && snapSourceY) {
                guides.push({
                    type: 'horizontal',
                    y: bestSnapY,
                    x1: Math.min(finalX, snapSourceY.x) - 30,
                    x2: Math.max(finalX, snapSourceY.x) + 30,
                    targetX: snapSourceY.x,
                    targetY: snapSourceY.y
                });
            }

            return {
                x: finalX,
                y: finalY,
                guides: guides
            };
        },

        renderSnapGuides: function(guides) {
            const group = document.getElementById('svgSnapGuidesGroup');
            if (!group) return;
            group.innerHTML = '';

            if (!Array.isArray(guides) || guides.length === 0) return;

            const strokeW = Math.max(0.6, (1.1 / this.zoom)).toFixed(2);
            const dashArr = `${Math.max(2, 3.5 / this.zoom).toFixed(1)} ${Math.max(1.5, 2.5 / this.zoom).toFixed(1)}`;
            const dotR = Math.max(1.6, (2.8 / this.zoom)).toFixed(2);

            guides.forEach(g => {
                if (g.type === 'vertical') {
                    const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                    line.setAttribute('x1', g.x);
                    line.setAttribute('y1', Math.max(0, g.y1));
                    line.setAttribute('x2', g.x);
                    line.setAttribute('y2', Math.min(650, g.y2));
                    line.setAttribute('stroke', '#00F0FF');
                    line.setAttribute('stroke-width', strokeW);
                    line.setAttribute('stroke-dasharray', dashArr);
                    line.setAttribute('pointer-events', 'none');
                    group.appendChild(line);

                    const targetDot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                    targetDot.setAttribute('cx', g.targetX);
                    targetDot.setAttribute('cy', g.targetY);
                    targetDot.setAttribute('r', dotR);
                    targetDot.setAttribute('fill', '#00F0FF');
                    targetDot.setAttribute('stroke', '#FFFFFF');
                    targetDot.setAttribute('stroke-width', strokeW);
                    targetDot.setAttribute('pointer-events', 'none');
                    group.appendChild(targetDot);
                } else if (g.type === 'horizontal') {
                    const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                    line.setAttribute('x1', Math.max(0, g.x1));
                    line.setAttribute('y1', g.y);
                    line.setAttribute('x2', Math.min(1000, g.x2));
                    line.setAttribute('y2', g.y);
                    line.setAttribute('stroke', '#00F0FF');
                    line.setAttribute('stroke-width', strokeW);
                    line.setAttribute('stroke-dasharray', dashArr);
                    line.setAttribute('pointer-events', 'none');
                    group.appendChild(line);

                    const targetDot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                    targetDot.setAttribute('cx', g.targetX);
                    targetDot.setAttribute('cy', g.targetY);
                    targetDot.setAttribute('r', dotR);
                    targetDot.setAttribute('fill', '#00F0FF');
                    targetDot.setAttribute('stroke', '#FFFFFF');
                    targetDot.setAttribute('stroke-width', strokeW);
                    targetDot.setAttribute('pointer-events', 'none');
                    group.appendChild(targetDot);
                }
            });
        },

        clearSnapGuides: function() {
            const group = document.getElementById('svgSnapGuidesGroup');
            if (group) group.innerHTML = '';
        },

        addPointToZoneAt: function(zone, clickX, clickY, segmentIdx) {
            if (!zone || !Array.isArray(zone.points)) return false;
            const n = zone.points.length;
            const p1 = zone.points[segmentIdx];
            const p2 = zone.points[(segmentIdx + 1) % n];

            const dx = p2.x - p1.x;
            const dy = p2.y - p1.y;
            const lenSq = dx * dx + dy * dy;
            let projX = clickX;
            let projY = clickY;

            if (lenSq > 0) {
                let t = ((clickX - p1.x) * dx + (clickY - p1.y) * dy) / lenSq;
                t = Math.max(0.04, Math.min(0.96, t));
                projX = Math.round(p1.x + t * dx);
                projY = Math.round(p1.y + t * dy);
            }

            const insertIdx = segmentIdx + 1;
            zone.points.splice(insertIdx, 0, { x: projX, y: projY });
            this.selectedPointIdx = insertIdx;
            this.render();
            this.syncToStandardTable();
            return true;
        },

        tryAddPointNearEdge: function(zone, clickX, clickY) {
            if (!zone || !Array.isArray(zone.points) || zone.points.length < 3) return false;
            const n = zone.points.length;
            let bestDist = Infinity;
            let bestIdx = -1;
            const maxThreshold = Math.max(16, 26 / this.zoom);

            for (let i = 0; i < n; i++) {
                const p1 = zone.points[i];
                const p2 = zone.points[(i + 1) % n];
                const dx = p2.x - p1.x;
                const dy = p2.y - p1.y;
                const lenSq = dx * dx + dy * dy;
                let dist;

                if (lenSq === 0) {
                    dist = Math.hypot(clickX - p1.x, clickY - p1.y);
                } else {
                    let t = ((clickX - p1.x) * dx + (clickY - p1.y) * dy) / lenSq;
                    t = Math.max(0, Math.min(1, t));
                    const projX = p1.x + t * dx;
                    const projY = p1.y + t * dy;
                    dist = Math.hypot(clickX - projX, clickY - projY);
                }

                if (dist < bestDist) {
                    bestDist = dist;
                    bestIdx = i;
                }
            }

            if (bestDist <= maxThreshold && bestIdx !== -1) {
                return this.addPointToZoneAt(zone, clickX, clickY, bestIdx);
            }
            return false;
        },

        renderTransformGizmo: function() {
            const group = document.getElementById('svgTransformGizmoGroup');
            if (!group) return;
            group.innerHTML = '';

            const selectedZone = this.getSelectedZone();
            if (!selectedZone || this.currentTool !== 'select' || this.isBuyerPreview || !selectedZone.points || selectedZone.points.length < 3) return;

            const xs = selectedZone.points.map(p => p.x);
            const ys = selectedZone.points.map(p => p.y);
            const minX = Math.min(...xs);
            const maxX = Math.max(...xs);
            const minY = Math.min(...ys);
            const maxY = Math.max(...ys);

            const pad = Math.max(6, 10 / this.zoom);
            const boxX = minX - pad;
            const boxY = minY - pad;
            const boxW = (maxX - minX) + (pad * 2);
            const boxH = (maxY - minY) + (pad * 2);
            const cx = (minX + maxX) / 2;
            const cy = (minY + maxY) / 2;

            const strokeW = Math.max(0.4, (0.85 / Math.pow(this.zoom, 1.15)));
            const sqSize = Math.max(3.0, (5.5 / Math.pow(this.zoom, 1.15)));
            const halfSq = sqSize / 2;
            const rotStemH = Math.max(12, 16 / this.zoom);

            const bboxRect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            bboxRect.setAttribute('x', boxX);
            bboxRect.setAttribute('y', boxY);
            bboxRect.setAttribute('width', boxW);
            bboxRect.setAttribute('height', boxH);
            bboxRect.setAttribute('fill', 'none');
            bboxRect.setAttribute('stroke', '#38BDF8');
            bboxRect.setAttribute('stroke-width', strokeW.toFixed(2));
            bboxRect.setAttribute('stroke-dasharray', `${Math.max(1.5, 2.5 / this.zoom).toFixed(1)} ${Math.max(1.0, 1.8 / this.zoom).toFixed(1)}`);
            bboxRect.style.pointerEvents = 'none';
            group.appendChild(bboxRect);

            const rotLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
            rotLine.setAttribute('x1', cx);
            rotLine.setAttribute('y1', boxY);
            rotLine.setAttribute('x2', cx);
            rotLine.setAttribute('y2', boxY - rotStemH);
            rotLine.setAttribute('stroke', '#38BDF8');
            rotLine.setAttribute('stroke-width', strokeW.toFixed(2));
            group.appendChild(rotLine);

            const rotHandle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
            rotHandle.setAttribute('cx', cx);
            rotHandle.setAttribute('cy', boxY - rotStemH);
            rotHandle.setAttribute('r', Math.max(1.8, (3.2 / Math.pow(this.zoom, 1.15))).toFixed(2));
            rotHandle.setAttribute('fill', '#38BDF8');
            rotHandle.setAttribute('stroke', '#FFFFFF');
            rotHandle.setAttribute('stroke-width', strokeW.toFixed(2));
            rotHandle.style.cursor = 'grab';
            rotHandle.title = 'Arrastra para Rotar / Girar la zona';

            rotHandle.onmousedown = (e) => {
                e.stopPropagation();
                this.startGizmoRotate(e, selectedZone, cx, cy);
            };
            group.appendChild(rotHandle);

            const corners = [
                { id: 'nw', x: boxX, y: boxY, cursor: 'nwse-resize', anchorX: maxX, anchorY: maxY },
                { id: 'ne', x: boxX + boxW, y: boxY, cursor: 'nesw-resize', anchorX: minX, anchorY: maxY },
                { id: 'se', x: boxX + boxW, y: boxY + boxH, cursor: 'nwse-resize', anchorX: minX, anchorY: minY },
                { id: 'sw', x: boxX, y: boxY + boxH, cursor: 'nesw-resize', anchorX: maxX, anchorY: minY }
            ];

            corners.forEach(c => {
                const cornerSq = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
                cornerSq.setAttribute('x', c.x - halfSq);
                cornerSq.setAttribute('y', c.y - halfSq);
                cornerSq.setAttribute('width', sqSize);
                cornerSq.setAttribute('height', sqSize);
                cornerSq.setAttribute('fill', '#FFFFFF');
                cornerSq.setAttribute('stroke', '#0284C7');
                cornerSq.setAttribute('stroke-width', strokeW.toFixed(2));
                cornerSq.setAttribute('rx', '1');
                cornerSq.style.cursor = c.cursor;
                cornerSq.title = 'Arrastra para Agrandar o Achicar la zona';

                cornerSq.onmousedown = (e) => {
                    e.stopPropagation();
                    this.startGizmoScale(e, selectedZone, c);
                };
                group.appendChild(cornerSq);
            });
        },

        startGizmoScale: function(e, zone, corner) {
            const startCoords = this.getSvgCoordinates(e);
            const anchorX = corner.anchorX;
            const anchorY = corner.anchorY;
            const origSpanX = Math.abs(startCoords.x - anchorX) || 1;
            const origSpanY = Math.abs(startCoords.y - anchorY) || 1;

            const origPoints = zone.points.map(p => ({ x: p.x, y: p.y }));
            const origSeats = Array.isArray(zone.seats) ? zone.seats.map(s => ({ ...s })) : [];
            const origLabelX = (zone.label_x !== undefined && zone.label_x !== null) ? zone.label_x : null;
            const origLabelY = (zone.label_y !== undefined && zone.label_y !== null) ? zone.label_y : null;

            const onMouseMove = (ev) => {
                const curCoords = this.getSvgCoordinates(ev);
                const curSpanX = Math.abs(curCoords.x - anchorX);
                const curSpanY = Math.abs(curCoords.y - anchorY);

                const scaleX = Math.max(0.1, curSpanX / origSpanX);
                const scaleY = Math.max(0.1, curSpanY / origSpanY);

                zone.points = origPoints.map(p => ({
                    x: Math.round(anchorX + (p.x - anchorX) * scaleX),
                    y: Math.round(anchorY + (p.y - anchorY) * scaleY)
                }));

                if (origSeats.length > 0) {
                    zone.seats = origSeats.map(s => ({
                        ...s,
                        x: Math.round(anchorX + (s.x - anchorX) * scaleX),
                        y: Math.round(anchorY + (s.y - anchorY) * scaleY)
                    }));
                }

                if (origLabelX !== null && origLabelY !== null) {
                    zone.label_x = Math.round(anchorX + (origLabelX - anchorX) * scaleX);
                    zone.label_y = Math.round(anchorY + (origLabelY - anchorY) * scaleY);
                }

                this.renderSvgZones();
                this.renderSvgSeats();
                this.renderSvgLabels();
                this.renderSvgHandles();
                this.renderTransformGizmo();
            };

            const onMouseUp = () => {
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
                this.syncToStandardTable();
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        startGizmoRotate: function(e, zone, cx, cy) {
            const startCoords = this.getSvgCoordinates(e);
            const startAngle = Math.atan2(startCoords.y - cy, startCoords.x - cx);

            const origPoints = zone.points.map(p => ({ x: p.x, y: p.y }));
            const origSeats = Array.isArray(zone.seats) ? zone.seats.map(s => ({ ...s })) : [];
            const origLabelX = (zone.label_x !== undefined && zone.label_x !== null) ? zone.label_x : null;
            const origLabelY = (zone.label_y !== undefined && zone.label_y !== null) ? zone.label_y : null;

            const onMouseMove = (ev) => {
                const curCoords = this.getSvgCoordinates(ev);
                const curAngle = Math.atan2(curCoords.y - cy, curCoords.x - cx);
                const deltaAngle = curAngle - startAngle;

                const cos = Math.cos(deltaAngle);
                const sin = Math.sin(deltaAngle);

                zone.points = origPoints.map(p => {
                    const dx = p.x - cx;
                    const dy = p.y - cy;
                    return {
                        x: Math.round(cx + dx * cos - dy * sin),
                        y: Math.round(cy + dx * sin + dy * cos)
                    };
                });

                if (origSeats.length > 0) {
                    zone.seats = origSeats.map(s => {
                        const dx = s.x - cx;
                        const dy = s.y - cy;
                        return {
                            ...s,
                            x: Math.round(cx + dx * cos - dy * sin),
                            y: Math.round(cy + dx * sin + dy * cos)
                        };
                    });
                }

                if (origLabelX !== null && origLabelY !== null) {
                    const ldx = origLabelX - cx;
                    const ldy = origLabelY - cy;
                    zone.label_x = Math.round(cx + ldx * cos - ldy * sin);
                    zone.label_y = Math.round(cy + ldx * sin + ldy * cos);
                }

                this.renderSvgZones();
                this.renderSvgSeats();
                this.renderSvgLabels();
                this.renderSvgHandles();
                this.renderTransformGizmo();
            };

            const onMouseUp = () => {
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
                this.syncToStandardTable();
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        renderPreviewLayer: function() {
            const group = document.getElementById('svgDrawPreviewGroup');
            if (!group) return;
            group.innerHTML = '';

            if (this.drawingPoints.length > 0) {
                const handleR = Math.max(2, 3.8 / this.zoom);

                for (let i = 0; i < this.drawingPoints.length; i++) {
                    const p = this.drawingPoints[i];
                    
                    const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                    circle.setAttribute('cx', p.x);
                    circle.setAttribute('cy', p.y);
                    circle.setAttribute('r', i === 0 ? (handleR * 1.35).toFixed(2) : handleR.toFixed(2));
                    circle.setAttribute('fill', i === 0 ? '#10B981' : '#FF5500');
                    circle.setAttribute('stroke', '#FFFFFF');
                    circle.setAttribute('stroke-width', (1.2 / this.zoom).toFixed(2));
                    
                    if (i === 0) {
                        circle.style.cursor = 'pointer';
                        circle.title = 'Haz clic aquí para cerrar el polígono';
                        circle.onclick = (e) => {
                            e.stopPropagation();
                            this.finishPolygonDrawing();
                        };
                    }

                    group.appendChild(circle);

                    if (i > 0) {
                        const prev = this.drawingPoints[i - 1];
                        const line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                        line.setAttribute('x1', prev.x);
                        line.setAttribute('y1', prev.y);
                        line.setAttribute('x2', p.x);
                        line.setAttribute('y2', p.y);
                        line.setAttribute('stroke', '#FF5500');
                        line.setAttribute('stroke-width', (1.5 / this.zoom).toFixed(2));
                        line.setAttribute('stroke-dasharray', `${(3 / this.zoom).toFixed(1)} ${(2 / this.zoom).toFixed(1)}`);
                        group.appendChild(line);
                    }
                }
            }
        },

        renderInspector: function() {
            const card = this._inspectorCardEl || document.getElementById('zoneInspectorCard');
            if (card) this._inspectorCardEl = card;
            const empty = document.getElementById('zoneInspectorEmpty');
            const z = this.getSelectedZone();

            if (!z) {
                if (card) card.style.display = 'none';
                if (empty) empty.style.display = 'block';
                return;
            }

            if (card) card.style.display = 'block';
            if (empty) empty.style.display = 'none';

            const isStage = this.isStageZone(z);

            // Título y visibilidad de controles del inspector
            const iconEl = document.getElementById('inspectorCardHeaderIcon');
            const textEl = document.getElementById('inspectorCardHeaderText');
            const labelEl = document.getElementById('inspectorZoneNameLabel');
            const commPresets = document.getElementById('inspectorCommercialNamePresets');
            const stagePresets = document.getElementById('inspectorStageNamePresets');
            const commProps = document.getElementById('inspectorCommercialPropsWrapper');

            if (isStage) {
                if (iconEl) iconEl.textContent = '🎪';
                if (textEl) textEl.textContent = 'Propiedades del Escenario / Área';
                if (labelEl) labelEl.textContent = 'NOMBRE DEL ESCENARIO / ÁREA';
                if (commPresets) commPresets.style.display = 'none';
                if (stagePresets) stagePresets.style.display = 'flex';
                if (commProps) commProps.style.display = 'none';
            } else {
                if (iconEl) iconEl.textContent = '✏️';
                if (textEl) textEl.textContent = 'Propiedades de Zona';
                if (labelEl) labelEl.textContent = 'NOMBRE DE LA ZONA';
                if (commPresets) commPresets.style.display = 'flex';
                if (stagePresets) stagePresets.style.display = 'none';
                if (commProps) commProps.style.display = 'flex';
            }

            const nameEl = document.getElementById('inspectorZoneName');
            if (nameEl && document.activeElement !== nameEl) nameEl.value = z.name || '';
            const capTypeEl = document.getElementById('inspectorZoneCapacityType');
            if (capTypeEl && document.activeElement !== capTypeEl) capTypeEl.value = isStage ? 'Escenario' : (z.capacity_type || 'General');
            const colorEl = document.getElementById('inspectorZoneColor');
            if (colorEl && document.activeElement !== colorEl) colorEl.value = z.color;
            const hexEl = document.getElementById('inspectorZoneColorHex');
            if (hexEl) hexEl.textContent = z.color;

            if (!isStage) {
                const priceEl = document.getElementById('inspectorZonePrice');
                if (priceEl && document.activeElement !== priceEl) priceEl.value = (parseFloat(z.price) || 0).toFixed(2);
                const capEl = document.getElementById('inspectorZoneCapacity');
                if (capEl && document.activeElement !== capEl) capEl.value = z.capacity || 0;

                const isPresale = !isStage && !!(z.presale_enabled === true || z.presale_enabled === 'true' || z.presale_enabled === 1 || z.has_presale === true || z.has_presale === 'true');
                const presaleCheck = document.getElementById('inspectorZonePresaleEnabled');
                if (presaleCheck) presaleCheck.checked = isPresale;
                const discEl = document.getElementById('inspectorZonePresaleDiscount');
                if (discEl) discEl.value = (z.presale_discount !== undefined && z.presale_discount !== null && parseFloat(z.presale_discount) > 0) ? z.presale_discount : 20;

                let pPrice;
                if (z.presale_price !== undefined && z.presale_price !== null && !isNaN(parseFloat(z.presale_price)) && parseFloat(z.presale_price) > 0) {
                    pPrice = parseFloat(z.presale_price);
                } else {
                    const tempDisc = (discEl && parseFloat(discEl.value) > 0) ? parseFloat(discEl.value) : 20;
                    pPrice = Math.max(0, (parseFloat(z.price) || 0) * (1 - (tempDisc / 100)));
                }
                const presaleDisp = document.getElementById('inspectorZonePresalePriceDisplay');
                if (presaleDisp) presaleDisp.value = pPrice.toFixed(2);

                const presaleGrid = document.getElementById('inspectorPresaleGrid');
                if (presaleGrid) {
                    presaleGrid.style.opacity = isPresale ? '1' : '0.5';
                    presaleGrid.style.pointerEvents = isPresale ? 'auto' : 'none';
                }

                const pStartEl = document.getElementById('inspectorZonePresaleStartDate');
                if (pStartEl) pStartEl.value = z.presale_start_date ? z.presale_start_date.split('T')[0].split(' ')[0] : '';

                const pEndEl = document.getElementById('inspectorZonePresaleEndDate');
                if (pEndEl) pEndEl.value = z.presale_end_date ? z.presale_end_date.split('T')[0].split(' ')[0] : '';

                const seatsCount = Array.isArray(z.seats) ? z.seats.length : 0;
                const badgeSeats = document.getElementById('inspectorSeatsBadge');
                if (badgeSeats) badgeSeats.textContent = seatsCount > 0 ? `✓ ${seatsCount} butacas numeradas activas` : '';

                const btnRemove = document.getElementById('btnRemoveSeats');
                if (btnRemove) btnRemove.style.display = seatsCount > 0 ? 'block' : 'none';

                const hintBox = document.getElementById('seatSubsectorHintBox');
                if (hintBox) hintBox.style.display = seatsCount > 0 ? 'block' : 'none';

                // Restaurar configuración de filas y asientos para la zona seleccionada
                const rowsInput = document.getElementById('seatGenRows');
                const colsInput = document.getElementById('seatGenCols');
                const rowTypeSelect = document.getElementById('seatGenRowType');
                const colTypeSelect = document.getElementById('seatGenColType');

                let savedRows = parseInt(z.seat_rows || z.rows) || null;
                let savedCols = parseInt(z.seat_cols || z.cols) || null;

                // Si no tiene rows/cols explícitos pero tiene asientos en z.seats, deducirlos automáticamente
                if ((!savedRows || !savedCols) && Array.isArray(z.seats) && z.seats.length > 0) {
                    const uniqueRows = new Set(z.seats.map(s => s.row).filter(Boolean));
                    const uniqueCols = new Set(z.seats.map(s => s.col).filter(Boolean));
                    if (uniqueRows.size > 0) savedRows = uniqueRows.size;
                    if (uniqueCols.size > 0) savedCols = uniqueCols.size;
                    if (!savedRows) {
                        const uniqueY = new Set(z.seats.map(s => Math.round(s.y || 0)));
                        if (uniqueY.size > 0) savedRows = uniqueY.size;
                    }
                    if (!savedCols) {
                        const uniqueX = new Set(z.seats.map(s => Math.round(s.x || 0)));
                        if (uniqueX.size > 0) savedCols = uniqueX.size;
                    }
                    z.seat_rows = savedRows;
                    z.seat_cols = savedCols;
                    z.rows = savedRows;
                    z.cols = savedCols;
                }

                if (rowsInput) {
                    rowsInput.value = savedRows || 5;
                }
                if (colsInput) {
                    colsInput.value = savedCols || 10;
                }

                let effRowType = z.seat_row_type || z.row_type || null;
                let effColType = z.seat_col_type || z.col_type || null;
                if (!effRowType && Array.isArray(z.seats) && z.seats.length > 0) {
                    if (z.seats.every(s => s.row === '' || s.row === null || s.row === undefined)) {
                        effRowType = 'none';
                        if (!effColType) effColType = 'sequential';
                    }
                }

                if (rowTypeSelect) {
                    rowTypeSelect.value = effRowType || 'letters';
                }
                if (colTypeSelect) {
                    colTypeSelect.value = effColType || 'numbers';
                }

                this.updateSeatNomenclaturePreview();
                this.renderInspectorSubsectors(z);
            }
        },

        renderZonesList: function() {
            const list = document.getElementById('zonesListContainer');
            const badge = document.getElementById('zonesCountBadge');
            const navBadge = document.getElementById('navInteractiveZoneCountBadge');
            const inspectorCard = this._inspectorCardEl || document.getElementById('zoneInspectorCard');
            if (inspectorCard) this._inspectorCardEl = inspectorCard;
            const inspectorEmpty = document.getElementById('zoneInspectorEmpty');

            if (badge) badge.textContent = this.zones.length;
            if (navBadge) navBadge.textContent = this.zones.length;

            const totalCap = this.zones
                .filter(z => !this.isStageZone(z))
                .reduce((sum, z) => sum + (parseInt(z.capacity) || 0), 0);

            if (typeof recalculateTotalCapacity === 'function') {
                recalculateTotalCapacity();
            } else {
                const capEl = document.getElementById('calculatedTotalCapacity');
                if (capEl) capEl.textContent = totalCap.toLocaleString();
                const capSummaryEl = document.getElementById('totalCapacitySummaryText');
                if (capSummaryEl) capSummaryEl.textContent = totalCap.toLocaleString() + ' entradas';
            }
            if (typeof syncQuotaSplitTable === 'function') {
                syncQuotaSplitTable();
            }
            if (!list) return;

            // Rescatar inspectorCard si fue insertado dentro de list para evitar destruirlo con innerHTML = ''
            if (inspectorCard && inspectorCard.parentElement === list) {
                if (inspectorEmpty && inspectorEmpty.parentElement) {
                    inspectorEmpty.parentElement.appendChild(inspectorCard);
                } else if (list.parentElement) {
                    list.parentElement.appendChild(inspectorCard);
                }
                inspectorCard.style.display = 'none';
            }

            list.innerHTML = '';

            if (this.zones.length === 0) {
                list.innerHTML = `<span style="font-size: 0.75rem; color: #94A3B8; text-align: center; display: block; padding: 0.85rem; background: rgba(255,255,255,0.02); border: 1px dashed rgba(255,255,255,0.1); border-radius: 10px;">No hay sectores creados aún. Usa las herramientas arriba para crear uno.</span>`;
                if (inspectorCard) inspectorCard.style.display = 'none';
                if (inspectorEmpty) inspectorEmpty.style.display = 'none';
                return;
            }

            let foundSelected = false;

            this.zones.forEach((z) => {
                const isSelected = (z.id === this.selectedZoneId);
                if (isSelected) foundSelected = true;

                const item = document.createElement('div');
                item.className = `zone-list-card ${isSelected ? 'active' : ''}`;
                item.onclick = (e) => {
                    if (e.target && e.target.closest('.btn-delete-action')) return;
                    if (this.selectedZoneId === z.id) {
                        this.selectedZoneId = null;
                        this.selectedPointIdx = null;
                        this.render();
                    } else {
                        this.selectZone(z.id);
                    }
                };

                const isStage = this.isStageZone(z);
                const hasSeats = !isStage && Array.isArray(z.seats) && z.seats.length > 0;
                const subCount = (!isStage && Array.isArray(z.subsectors)) ? z.subsectors.filter(sb => Array.isArray(z.seats) && z.seats.some(s => s.subsector_id === sb.id)).length : 0;

                let subtitleHtml = '';
                if (isStage) {
                    subtitleHtml = '<span style="color: #94A3B8; font-size: 0.7rem; display: block; margin-top: 2px;">🎪 Área Estructural (Sin aforo)</span>';
                } else if (subCount > 0) {
                    subtitleHtml = `<span style="color: #F472B6; font-size: 0.7rem; display: block; margin-top: 2px; font-weight: 700;">🎨 ${subCount} subsector${subCount > 1 ? 'es' : ''} • Base S/ ${(parseFloat(z.price) || 0).toFixed(2)}</span>`;
                } else {
                    subtitleHtml = `<span style="color: #94A3B8; font-size: 0.7rem; display: block; margin-top: 2px;">S/ ${(parseFloat(z.price) || 0).toFixed(2)}</span>`;
                }

                item.innerHTML = `
                    <div style="display: flex; align-items: center; gap: 0.6rem; min-width: 0;">
                        <span style="width: 14px; height: 14px; border-radius: 4px; background: ${z.color}; flex-shrink: 0; box-shadow: 0 0 8px ${z.color}88;"></span>
                        <div style="min-width: 0;">
                            <div style="display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap;">
                                <strong style="color: #FFFFFF; font-size: 0.825rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 155px;">${z.name}</strong>
                                ${isStage ? '<span style="font-size: 0.625rem; background: rgba(56,189,248,0.2); color: #38BDF8; padding: 1px 5px; border-radius: 4px; font-weight: 800;">🎪 Escenario</span>' : ''}
                                ${hasSeats ? '<span style="font-size: 0.625rem; background: rgba(16,185,129,0.2); color: #10B981; padding: 1px 5px; border-radius: 4px; font-weight: 800;">🪑 ' + z.seats.length + ' butacas</span>' : ''}
                                ${subCount > 0 ? '<span style="font-size: 0.625rem; background: rgba(236,72,153,0.2); color: #F472B6; padding: 1px 5px; border-radius: 4px; font-weight: 800;">🎨 ' + subCount + ' sub</span>' : ''}
                                ${(!isStage && z.presale_enabled) ? '<span style="font-size: 0.625rem; background: rgba(255,85,0,0.2); color: #FF5500; padding: 1px 4px; border-radius: 4px; font-weight: 800;">🔥 Preventa</span>' : ''}
                            </div>
                            ${subtitleHtml}
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.4rem; flex-shrink: 0;">
                        <span style="font-size: 0.7rem; font-weight: 700; color: ${isSelected ? '#FF5500' : '#64748B'};">${isSelected ? '▲ Cerrar' : '▼ Editar'}</span>
                        <button type="button" class="dash-btn-icon-action btn-delete-action" style="padding: 3px 5px; font-size: 0.75rem;" onclick="event.stopPropagation(); SeatMapEditor.deleteZoneById('${z.id}')" title="Eliminar Sector">🗑️</button>
                    </div>
                `;
                list.appendChild(item);

                // Si esta zona está seleccionada, colocar el inspector de propiedades directamente debajo de este card
                if (isSelected && inspectorCard) {
                    list.appendChild(inspectorCard);
                    inspectorCard.style.display = 'block';
                }
            });

            if (inspectorEmpty) {
                inspectorEmpty.style.display = foundSelected ? 'none' : 'block';
            }
        },

        deleteZoneById: function(id) {
            this.zones = this.zones.filter(z => z.id !== id);
            if (this.selectedZoneId === id) {
                this.selectedZoneId = this.zones.length > 0 ? this.zones[0].id : null;
                this.selectedPointIdx = null;
            }
            this.render();
            this.syncToStandardTable();
        },

        getSvgCoordinates: function(e) {

            const svg = document.getElementById('seatMapSvg');
            if (!svg) return { x: 0, y: 0 };
            const pt = svg.createSVGPoint();
            pt.x = e.clientX;
            pt.y = e.clientY;
            return pt.matrixTransform(svg.getScreenCTM().inverse());
        },

        onSvgClick: function(e) {
            this.hideContextMenu();

            const coords = this.getSvgCoordinates(e);
            const x = Math.round(coords.x);
            const y = Math.round(coords.y);

            if (this.currentTool === 'polygon') {
                if (this.drawingPoints.length >= 3) {
                    const first = this.drawingPoints[0];
                    const dist = Math.hypot(x - first.x, y - first.y);
                    if (dist < 20) {
                        this.finishPolygonDrawing();
                        return;
                    }
                }

                this.drawingPoints.push({ x, y });
                this.renderPreviewLayer();
            } else if (this.currentTool === 'rect') {
                if (!this.rectStartPoint) {
                    this.rectStartPoint = { x, y };
                    this.drawingPoints = [{ x, y }];
                } else {
                    const p1 = this.rectStartPoint;
                    const p2 = { x, y };
                    const minX = Math.min(p1.x, p2.x);
                    const maxX = Math.max(p1.x, p2.x);
                    const minY = Math.min(p1.y, p2.y);
                    const maxY = Math.max(p1.y, p2.y);

                    if (maxX - minX > 20 && maxY - minY > 20) {
                        const newZone = {
                            id: 'zone_rect_' + Date.now(),
                            name: 'Campo',
                            capacity: 100,
                            price: 50.00,
                            capacity_type: 'Campo',
                            color: '#FF5500',
                            presale_enabled: false,
                            presale_discount: 20,
                            points: [
                                { x: minX, y: minY },
                                { x: maxX, y: minY },
                                { x: maxX, y: maxY },
                                { x: minX, y: maxY }
                            ],
                            seats: []
                        };
                        this.zones.push(newZone);
                        this.selectedZoneId = newZone.id;
                        this.selectedPointIdx = null;
                        this.setTool('select');
                        this.render();
                        this.syncToStandardTable();
                    }
                    this.rectStartPoint = null;
                    this.drawingPoints = [];
                }
            }
        },

        onSvgMouseMove: function(e) {
            if (this.currentTool === 'polygon' && this.drawingPoints.length > 0) {
                const coords = this.getSvgCoordinates(e);
                const last = this.drawingPoints[this.drawingPoints.length - 1];
                let previewLine = document.getElementById('tempRubberBandLine');
                if (!previewLine) {
                    previewLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                    previewLine.setAttribute('id', 'tempRubberBandLine');
                    previewLine.setAttribute('stroke', '#FF5500');
                    previewLine.setAttribute('stroke-width', (1.5 / this.zoom).toFixed(2));
                    previewLine.setAttribute('stroke-dasharray', `${(3 / this.zoom).toFixed(1)} ${(2 / this.zoom).toFixed(1)}`);
                    document.getElementById('svgDrawPreviewGroup')?.appendChild(previewLine);
                }
                previewLine.setAttribute('x1', last.x);
                previewLine.setAttribute('y1', last.y);
                previewLine.setAttribute('x2', Math.round(coords.x));
                previewLine.setAttribute('y2', Math.round(coords.y));
            }
        },

        onSvgDoubleClick: function(e) {
            e.preventDefault();
            e.stopPropagation();
            if (this.currentTool === 'polygon' && this.drawingPoints.length >= 3) {
                this.finishPolygonDrawing();
                return;
            }

            if (this.currentTool === 'select' && this.selectedZoneId) {
                const zone = this.getSelectedZone();
                if (zone && Array.isArray(zone.points) && zone.points.length >= 3) {
                    const coords = this.getSvgCoordinates(e);
                    const added = this.tryAddPointNearEdge(zone, coords.x, coords.y);
                    if (added) return;
                }
            }
        },

        finishPolygonDrawing: function() {
            if (this.drawingPoints.length < 3) {
                alert('Un polígono necesita al menos 3 vértices.');
                return;
            }

            const newZone = {
                id: 'zone_poly_' + Date.now(),
                name: 'Campo',
                capacity: 100,
                price: 50.00,
                capacity_type: 'Campo',
                color: '#FF5500',
                presale_enabled: false,
                presale_discount: 20,
                points: [...this.drawingPoints],
                seats: []
            };

            this.zones.push(newZone);
            this.selectedZoneId = newZone.id;
            this.selectedPointIdx = null;
            this.drawingPoints = [];
            this.setTool('select');
            this.render();
            this.syncToStandardTable();
        },

        cancelPolygonDrawing: function() {
            this.drawingPoints = [];
            this.rectStartPoint = null;
            this.setTool('select');
        },

        onHandleMouseMove: function(e) {
            if (!SeatMapEditor.draggingHandle) return;
            const rawCoords = SeatMapEditor.getSvgCoordinates(e);
            const z = SeatMapEditor.zones.find(item => item.id === SeatMapEditor.draggingHandle.zoneId);
            if (z && z.points[SeatMapEditor.draggingHandle.pointIdx]) {
                const snapped = SeatMapEditor.calculateMagnetSnap(rawCoords.x, rawCoords.y, z.id, SeatMapEditor.draggingHandle.pointIdx);
                z.points[SeatMapEditor.draggingHandle.pointIdx].x = snapped.x;
                z.points[SeatMapEditor.draggingHandle.pointIdx].y = snapped.y;
                SeatMapEditor.renderSvgZones();
                SeatMapEditor.renderSvgHandlesFast();
                SeatMapEditor.renderTransformGizmo();
                SeatMapEditor.renderSnapGuides(snapped.guides);
            }
        },

        onHandleMouseUp: function() {
            SeatMapEditor.draggingHandle = null;
            SeatMapEditor.clearSnapGuides();
            window.removeEventListener('mousemove', SeatMapEditor.onHandleMouseMove);
            window.removeEventListener('mouseup', SeatMapEditor.onHandleMouseUp);
            SeatMapEditor.render();
            SeatMapEditor.syncToStandardTable();
        },

        zoomIn: function() {
            this.zoom = Math.min(4.0, this.zoom + 0.2);
            this.render();
        },

        zoomOut: function() {
            this.zoom = Math.max(0.3, this.zoom - 0.2);
            this.render();
        },

        resetView: function() {
            this.zoom = 1.0;
            this.pan = { x: 0, y: 0 };
            this.render();
        },

        setBgOpacity: function(val) {
            this.bgOpacity = val / 100;
            const img = document.getElementById('seatMapBgImage');
            if (img) img.style.opacity = this.bgOpacity;
            const lbl = document.getElementById('mapOpacityLabel');
            if (lbl) lbl.textContent = `${val}%`;
        },

        updateZoomTransform: function() {
            const layer = document.getElementById('seatMapTransformLayer');
            const zoomDisplay = document.getElementById('zoomLevelDisplay');
            if (layer) {
                layer.style.transform = `translate(${this.pan.x}px, ${this.pan.y}px) scale(${this.zoom})`;
            }
            if (zoomDisplay) {
                zoomDisplay.textContent = `${Math.round(this.zoom * 100)}%`;
            }
        },

        onViewportMouseDown: function(e) {
            if (e.target.closest('#seatSelectionActionBar') || e.target.closest('#buyerPreviewOverlay') || e.target.closest('#seatContextMenu') || e.target.closest('#zoneContextMenu')) return;

            if (!this.isBuyerPreview && e.button === 0 && (this.currentTool === 'select_seats' || (e.shiftKey && this.currentTool === 'select'))) {
                e.preventDefault();
                this.startSeatMarqueeSelection(e);
                return;
            }

            if (e.target.tagName === 'rect' || e.target.tagName === 'polygon' || e.target.tagName === 'circle' || e.target.tagName === 'line' || e.target.tagName === 'text' || e.target.closest('#svgHandlesGroup') || e.target.closest('#svgLabelsGroup') || e.target.closest('#svgZonesGroup')) return;
            if (this.currentTool !== 'select' && !this.isBuyerPreview) return;

            this.selectedPointIdx = null;
            this.renderSvgHandles();

            this.isPanning = true;
            this.panStart = { x: e.clientX - this.pan.x, y: e.clientY - this.pan.y };
            const viewport = document.getElementById('seatMapViewport');
            if (viewport) viewport.style.cursor = 'grabbing';

            const onMouseMove = (ev) => {
                if (!this.isPanning) return;
                this.pan.x = ev.clientX - this.panStart.x;
                this.pan.y = ev.clientY - this.panStart.y;
                this.updateZoomTransform();
            };

            const onMouseUp = () => {
                this.isPanning = false;
                if (viewport) viewport.style.cursor = 'default';
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        onViewportWheel: function(e) {
            e.preventDefault();
            const delta = e.deltaY > 0 ? -0.12 : 0.12;
            this.zoom = Math.min(4.0, Math.max(0.3, this.zoom + delta));
            this.render();
        },

        toggleBuyerPreview: function() {
            this.isBuyerPreview = !this.isBuyerPreview;
            this.buyerPreviewSelectedSeats = [];
            const tt = document.getElementById('editorBuyerTooltip');
            if (tt) tt.style.display = 'none';
            const btn = document.getElementById('btnBuyerPreviewToggle');
            if (btn) {
                btn.style.background = this.isBuyerPreview ? '#06B6D4' : 'rgba(6, 182, 212, 0.15)';
                btn.style.color = this.isBuyerPreview ? '#000000' : '#06B6D4';
            }
            this.render();
        },

        // =========================================================================
        // SELECCIÓN DE BUTACAS & CREACIÓN DE SUBSECTORES EN LIENZO
        // =========================================================================
        toggleSeatSelection: function(zoneId, seatId) {
            if (this.selectedZoneId !== zoneId) {
                this.selectedZoneId = zoneId;
                this.selectedPointIdx = null;
            }
            if (this.selectedSeatZoneId !== zoneId) {
                this.selectedSeatZoneId = zoneId;
                this.selectedSeatIds = [];
            }
            const idx = this.selectedSeatIds.indexOf(seatId);
            if (idx === -1) {
                this.selectedSeatIds.push(seatId);
            } else {
                this.selectedSeatIds.splice(idx, 1);
            }
            if (this.selectedSeatIds.length === 0) {
                this.selectedSeatZoneId = null;
            }
            this.render();
        },

        clearSeatSelection: function(skipRender = false) {
            this.selectedSeatIds = [];
            this.selectedSeatZoneId = null;
            if (!skipRender) {
                this.render();
            } else {
                this.updateSeatSelectionBar();
            }
        },

        startSeatMarqueeSelection: function(e) {
            const startCoords = this.getSvgCoordinates(e);
            this.isMarqueeSelecting = true;
            this.marqueeStart = startCoords;
            const marqueeGroup = document.getElementById('svgMarqueeSelectGroup');

            const drawRect = (x1, y1, x2, y2) => {
                if (!marqueeGroup) return;
                const rx = Math.min(x1, x2);
                const ry = Math.min(y1, y2);
                const rw = Math.abs(x2 - x1);
                const rh = Math.abs(y2 - y1);
                marqueeGroup.innerHTML = `<rect x="${rx}" y="${ry}" width="${rw}" height="${rh}" fill="rgba(0, 240, 255, 0.14)" stroke="#00F0FF" stroke-width="${(1.5 / this.zoom).toFixed(2)}" stroke-dasharray="4 3" rx="3"/>`;
            };

            const onMouseMove = (ev) => {
                if (!this.isMarqueeSelecting) return;
                const cur = this.getSvgCoordinates(ev);
                drawRect(startCoords.x, startCoords.y, cur.x, cur.y);
            };

            const onMouseUp = (ev) => {
                this.isMarqueeSelecting = false;
                if (marqueeGroup) marqueeGroup.innerHTML = '';
                window.removeEventListener('mousemove', onMouseMove);
                window.removeEventListener('mouseup', onMouseUp);

                const endCoords = this.getSvgCoordinates(ev);
                const minX = Math.min(startCoords.x, endCoords.x);
                const maxX = Math.max(startCoords.x, endCoords.x);
                const minY = Math.min(startCoords.y, endCoords.y);
                const maxY = Math.max(startCoords.y, endCoords.y);

                if (maxX - minX < 4 && maxY - minY < 4) {
                    return;
                }

                // Determinar en qué zona caen las butacas marcadas (priorizar zona activa o primera zona con seats dentro)
                const candidateZones = [];
                const activeZ = this.getSelectedZone();
                if (activeZ && Array.isArray(activeZ.seats) && activeZ.seats.length > 0) {
                    candidateZones.push(activeZ);
                }
                (this.zones || []).forEach(z => {
                    if ((!activeZ || z.id !== activeZ.id) && Array.isArray(z.seats) && z.seats.length > 0) {
                        candidateZones.push(z);
                    }
                });

                let matchedZone = null;
                let matchedIds = [];

                for (const cz of candidateZones) {
                    const hits = [];
                    cz.seats.forEach((s, sIdx) => {
                        const sid = s.id || `${cz.id}_idx_${sIdx}`;
                        if (!s.id) s.id = sid;
                        if (s.x >= minX && s.x <= maxX && s.y >= minY && s.y <= maxY) {
                            hits.push(sid);
                        }
                    });
                    if (hits.length > 0) {
                        matchedZone = cz;
                        matchedIds = hits;
                        break;
                    }
                }

                if (matchedZone && matchedIds.length > 0) {
                    this.selectedZoneId = matchedZone.id;
                    if (this.selectedSeatZoneId !== matchedZone.id) {
                        this.selectedSeatZoneId = matchedZone.id;
                        this.selectedSeatIds = [];
                    }
                    matchedIds.forEach(sid => {
                        if (!this.selectedSeatIds.includes(sid)) {
                            this.selectedSeatIds.push(sid);
                        }
                    });
                    this.render();
                }
            };

            window.addEventListener('mousemove', onMouseMove);
            window.addEventListener('mouseup', onMouseUp);
        },

        updateSeatSelectionBar: function() {
            const bar = document.getElementById('seatSelectionActionBar');
            const countEl = document.getElementById('seatSelectionCountText');
            const removeSubBtn = document.getElementById('btnRemoveSeatsFromSubsector');
            if (!bar) return;

            if (this.isBuyerPreview || !this.selectedSeatIds || this.selectedSeatIds.length === 0 || !this.selectedSeatZoneId) {
                bar.style.display = 'none';
                return;
            }

            const z = this.zones.find(item => item.id === this.selectedSeatZoneId);
            if (!z || !Array.isArray(z.seats)) {
                bar.style.display = 'none';
                return;
            }

            const hasSubAssigned = z.seats.some(s => this.selectedSeatIds.includes(s.id) && !!s.subsector_id);
            if (countEl) countEl.textContent = this.selectedSeatIds.length;
            if (removeSubBtn) removeSubBtn.style.display = hasSubAssigned ? 'inline-flex' : 'none';
            bar.style.display = 'flex';
        },

        showSeatContextMenu: function(e, zoneId, seatId) {
            if (this.selectedSeatZoneId !== zoneId) {
                this.selectedSeatZoneId = zoneId;
                this.selectedSeatIds = [seatId];
            } else if (!this.selectedSeatIds.includes(seatId)) {
                this.selectedSeatIds.push(seatId);
            }
            this.selectedZoneId = zoneId;
            this.render();

            const z = this.zones.find(item => item.id === zoneId);
            const menu = document.getElementById('seatContextMenu');
            if (!z || !menu) return;

            const titleEl = document.getElementById('seatCtxTitle');
            const subEl = document.getElementById('seatCtxSubtitle');
            const existingContainer = document.getElementById('seatCtxExistingSubsectors');
            const removeBtn = document.getElementById('seatCtxRemoveSubBtn');

            if (titleEl) titleEl.textContent = `${this.selectedSeatIds.length} BUTACA(S) EN "${z.name}"`;
            if (subEl) subEl.textContent = 'Agrupar sin perder el correlativo';

            if (existingContainer) {
                existingContainer.innerHTML = '';
                const subs = Array.isArray(z.subsectors) ? z.subsectors : [];
                subs.forEach(sub => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'ctx-menu-item';
                    btn.innerHTML = `<span style="width: 10px; height: 10px; border-radius: 3px; background: ${sub.color || '#EC4899'}; display: inline-block;"></span> <strong>Mover a "${sub.name}"</strong>`;
                    btn.onclick = () => {
                        this.hideSeatContextMenu();
                        this.assignSeatsToSubsector(z.id, this.selectedSeatIds, sub.id);
                    };
                    existingContainer.appendChild(btn);
                });
            }

            const hasSubAssigned = z.seats.some(s => this.selectedSeatIds.includes(s.id) && !!s.subsector_id);
            if (removeBtn) removeBtn.style.display = hasSubAssigned ? 'flex' : 'none';

            menu.style.display = 'block';
            let x = e.clientX;
            let y = e.clientY;
            if (x + 255 > window.innerWidth) x = window.innerWidth - 265;
            if (y + 240 > window.innerHeight) y = window.innerHeight - 250;
            menu.style.left = `${x}px`;
            menu.style.top = `${y}px`;
        },

        hideSeatContextMenu: function() {
            const menu = document.getElementById('seatContextMenu');
            if (menu) menu.style.display = 'none';
        },

        openSubsectorModal: function(editSubId = null) {
            this.hideSeatContextMenu();
            const z = editSubId ? this.getSelectedZone() : (this.zones.find(item => item.id === this.selectedSeatZoneId) || this.getSelectedZone());
            if (!z) return;

            if (!editSubId && (!this.selectedSeatIds || this.selectedSeatIds.length === 0)) {
                alert('Selecciona primero al menos una butaca en el lienzo.');
                return;
            }

            const overlay = document.getElementById('subsectorModalOverlay');
            const editIdEl = document.getElementById('subsectorEditId');
            const titleEl = document.getElementById('subsectorModalTitle');
            const subEl = document.getElementById('subsectorModalSubtitle');
            const targetBox = document.getElementById('subsectorTargetModeBox');
            const targetSel = document.getElementById('subsectorTargetSelect');
            const nameInput = document.getElementById('subsectorNameInput');
            const priceInput = document.getElementById('subsectorPriceInput');
            const colorInput = document.getElementById('subsectorColorInput');
            const colorHex = document.getElementById('subsectorColorHex');
            const fieldsGroup = document.getElementById('subsectorFieldsGroup');

            if (!overlay) return;

            const existingSubs = Array.isArray(z.subsectors) ? z.subsectors : [];
            const editSub = editSubId ? existingSubs.find(sb => sb.id === editSubId) : null;

            if (editIdEl) editIdEl.value = editSub ? editSub.id : '';

            if (editSub) {
                if (titleEl) titleEl.textContent = `✏️ Editar Subsector "${editSub.name}"`;
                if (subEl) subEl.textContent = `Sector base: ${z.name}`;
                if (targetBox) targetBox.style.display = 'none';
                if (fieldsGroup) fieldsGroup.style.display = 'flex';
                if (nameInput) nameInput.value = editSub.name || '';
                if (priceInput) priceInput.value = (parseFloat(editSub.price ?? z.price) || 0).toFixed(2);
                const c = editSub.color || '#EC4899';
                if (colorInput) colorInput.value = c;
                if (colorHex) colorHex.textContent = c.toUpperCase();
            } else {
                if (titleEl) titleEl.textContent = `🎨 Crear Subsector (${this.selectedSeatIds.length} butacas)`;
                if (subEl) subEl.textContent = `Sector base: ${z.name} • Conserva el correlativo intacto`;

                if (targetBox && targetSel) {
                    if (existingSubs.length > 0) {
                        targetSel.innerHTML = '<option value="__new__">✨ Crear un nuevo subsector</option>';
                        existingSubs.forEach(sb => {
                            targetSel.innerHTML += `<option value="${sb.id}">➕ Agregar a "${sb.name}" (S/ ${(parseFloat(sb.price) || 0).toFixed(2)})</option>`;
                        });
                        targetSel.value = '__new__';
                        targetBox.style.display = 'block';
                    } else {
                        targetBox.style.display = 'none';
                    }
                }
                if (fieldsGroup) fieldsGroup.style.display = 'flex';
                if (nameInput) nameInput.value = `${z.name} CENTRAL`;
                if (priceInput) priceInput.value = (parseFloat(z.price) || 50).toFixed(2);

                const palette = ['#EC4899', '#06B6D4', '#3B82F6', '#10B981', '#8B5CF6', '#F59E0B'];
                const nextColor = palette[existingSubs.length % palette.length];
                if (colorInput) colorInput.value = nextColor;
                if (colorHex) colorHex.textContent = nextColor.toUpperCase();
            }

            overlay.style.display = 'flex';
            setTimeout(() => { if (nameInput) { nameInput.focus(); nameInput.select(); } }, 50);
        },

        closeSubsectorModal: function() {
            const overlay = document.getElementById('subsectorModalOverlay');
            if (overlay) overlay.style.display = 'none';
        },

        onSubsectorTargetModeChange: function() {
            const targetSel = document.getElementById('subsectorTargetSelect');
            const fieldsGroup = document.getElementById('subsectorFieldsGroup');
            if (!targetSel || !fieldsGroup) return;
            fieldsGroup.style.display = (targetSel.value === '__new__') ? 'flex' : 'none';
        },

        applySubsectorNameSuffix: function(suffix) {
            const z = this.zones.find(item => item.id === this.selectedSeatZoneId) || this.getSelectedZone();
            const nameInput = document.getElementById('subsectorNameInput');
            if (!nameInput) return;
            const base = z && z.name ? z.name.trim() : 'SECTOR';
            nameInput.value = `${base} ${suffix}`.trim();
        },

        setSubsectorModalColor: function(hex) {
            const colorInput = document.getElementById('subsectorColorInput');
            const colorHex = document.getElementById('subsectorColorHex');
            if (colorInput) colorInput.value = hex;
            if (colorHex) colorHex.textContent = hex.toUpperCase();
        },

        saveSubsectorModal: function() {
            const editId = document.getElementById('subsectorEditId')?.value || '';
            const z = editId ? this.getSelectedZone() : (this.zones.find(item => item.id === this.selectedSeatZoneId) || this.getSelectedZone());
            if (!z) return;

            if (!Array.isArray(z.subsectors)) z.subsectors = [];

            const targetBox = document.getElementById('subsectorTargetModeBox');
            const targetSel = document.getElementById('subsectorTargetSelect');
            if (!editId && targetBox && targetBox.style.display !== 'none' && targetSel && targetSel.value !== '__new__') {
                this.assignSeatsToSubsector(z.id, this.selectedSeatIds, targetSel.value);
                this.closeSubsectorModal();
                return;
            }

            const rawName = (document.getElementById('subsectorNameInput')?.value || '').trim();
            if (!rawName) {
                alert('Ingresa un nombre para el subsector.');
                return;
            }
            const price = parseFloat(document.getElementById('subsectorPriceInput')?.value) || 0;
            const color = document.getElementById('subsectorColorInput')?.value || '#EC4899';

            if (editId) {
                const sub = z.subsectors.find(sb => sb.id === editId);
                if (sub) {
                    sub.name = rawName;
                    sub.price = price;
                    sub.color = color;
                    (z.seats || []).forEach(s => {
                        if (s.subsector_id === editId) {
                            s.subsector_name = rawName;
                            s.subsector_color = color;
                        }
                    });
                }
                this.closeSubsectorModal();
                this.render();
                this.syncToStandardTable();
                return;
            }

            // Verificar si ya existe un subsector con exactamente el mismo nombre
            let sub = z.subsectors.find(sb => sb.name.trim().toLowerCase() === rawName.toLowerCase());
            if (!sub) {
                sub = {
                    id: 'sub_' + Date.now() + '_' + Math.floor(Math.random() * 1000),
                    name: rawName,
                    price: price,
                    color: color,
                    capacity: 0
                };
                z.subsectors.push(sub);
            } else {
                sub.price = price;
                sub.color = color;
            }

            this.closeSubsectorModal();
            this.assignSeatsToSubsector(z.id, this.selectedSeatIds, sub.id);
        },

        assignSeatsToSubsector: function(zoneId, seatIds, subId) {
            const z = this.zones.find(item => item.id === zoneId);
            if (!z || !Array.isArray(z.subsectors) || !Array.isArray(z.seats)) return;
            const sub = z.subsectors.find(sb => sb.id === subId);
            if (!sub) return;

            z.seats.forEach(s => {
                if (seatIds.includes(s.id)) {
                    s.subsector_id = sub.id;
                    s.subsector_name = sub.name;
                    s.subsector_color = sub.color;
                }
            });

            this.cleanupEmptySubsectors(z);
            this.selectedSeatIds = [];
            this.selectedSeatZoneId = null;
            this.render();
            this.syncToStandardTable();
        },

        removeSelectedSeatsFromSubsector: function() {
            this.hideSeatContextMenu();
            const z = this.zones.find(item => item.id === this.selectedSeatZoneId);
            if (!z || !Array.isArray(z.seats)) return;

            z.seats.forEach(s => {
                if (this.selectedSeatIds.includes(s.id)) {
                    delete s.subsector_id;
                    delete s.subsector_name;
                    delete s.subsector_color;
                }
            });

            this.cleanupEmptySubsectors(z);
            this.selectedSeatIds = [];
            this.selectedSeatZoneId = null;
            this.render();
            this.syncToStandardTable();
        },

        cleanupEmptySubsectors: function(z) {
            if (!z || !Array.isArray(z.subsectors)) return;
            z.subsectors = z.subsectors.filter(sub => {
                const count = (z.seats || []).filter(s => s.subsector_id === sub.id).length;
                sub.capacity = count;
                return count > 0;
            });
        },

        selectSubsectorSeats: function(subId) {
            const z = this.getSelectedZone();
            if (!z || !Array.isArray(z.seats)) return;
            const ids = z.seats.filter(s => s.subsector_id === subId).map(s => s.id).filter(Boolean);
            if (ids.length === 0) return;
            this.selectedSeatZoneId = z.id;
            this.selectedSeatIds = ids;
            this.render();
        },

        deleteSubsector: function(subId) {
            const z = this.getSelectedZone();
            if (!z || !Array.isArray(z.subsectors)) return;
            const sub = z.subsectors.find(sb => sb.id === subId);
            if (!sub) return;
            if (!confirm(`¿Quitar el subsector "${sub.name}"? Sus butacas volverán al sector base "${z.name}" manteniendo su numeración.`)) {
                return;
            }
            (z.seats || []).forEach(s => {
                if (s.subsector_id === subId) {
                    delete s.subsector_id;
                    delete s.subsector_name;
                    delete s.subsector_color;
                }
            });
            z.subsectors = z.subsectors.filter(sb => sb.id !== subId);
            this.render();
            this.syncToStandardTable();
        },

        renderInspectorSubsectors: function(z) {
            const box = document.getElementById('inspectorSubsectorsBox');
            const listEl = document.getElementById('inspectorSubsectorsList');
            const countBadge = document.getElementById('inspectorSubsectorsCount');
            if (!box || !listEl) return;

            const subs = Array.isArray(z.subsectors) ? z.subsectors : [];
            const seats = Array.isArray(z.seats) ? z.seats : [];
            const activeSubs = subs.filter(sb => seats.some(s => s.subsector_id === sb.id));

            if (activeSubs.length === 0 || seats.length === 0) {
                box.style.display = 'none';
                return;
            }

            box.style.display = 'block';
            if (countBadge) countBadge.textContent = activeSubs.length;
            listEl.innerHTML = '';

            const assignedCount = seats.filter(s => !!s.subsector_id && activeSubs.some(sb => sb.id === s.subsector_id)).length;
            const baseRemaining = seats.length - assignedCount;

            if (baseRemaining > 0) {
                const baseRow = document.createElement('div');
                baseRow.style.cssText = 'display: flex; align-items: center; justify-content: space-between; background: rgba(255,255,255,0.03); border: 1px dashed rgba(255,255,255,0.14); border-radius: 8px; padding: 0.4rem 0.55rem;';
                baseRow.innerHTML = `
                    <div style="display: flex; align-items: center; gap: 0.45rem; min-width: 0;">
                        <span style="width: 11px; height: 11px; border-radius: 3px; background: ${z.color}; flex-shrink: 0;"></span>
                        <div style="min-width: 0;">
                            <div style="font-size: 0.74rem; font-weight: 800; color: #E2E8F0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">${z.name} (Sin subsector)</div>
                            <div style="font-size: 0.65rem; color: #94A3B8;">${baseRemaining} butacas • S/ ${(parseFloat(z.price) || 0).toFixed(2)}</div>
                        </div>
                    </div>
                `;
                listEl.appendChild(baseRow);
            }

            activeSubs.forEach(sub => {
                const subSeatsCount = seats.filter(s => s.subsector_id === sub.id).length;
                const row = document.createElement('div');
                row.style.cssText = 'display: flex; align-items: center; justify-content: space-between; gap: 0.4rem; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.12); border-radius: 8px; padding: 0.42rem 0.55rem;';
                row.innerHTML = `
                    <div style="display: flex; align-items: center; gap: 0.45rem; min-width: 0; flex: 1;">
                        <span style="width: 12px; height: 12px; border-radius: 3px; background: ${sub.color || z.color}; flex-shrink: 0;"></span>
                        <div style="min-width: 0;">
                            <div style="font-size: 0.75rem; font-weight: 800; color: #FFFFFF; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">${sub.name}</div>
                            <div style="font-size: 0.66rem; color: #10B981; font-weight: 700;">${subSeatsCount} butacas • S/ ${(parseFloat(sub.price ?? z.price) || 0).toFixed(2)}</div>
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.25rem; flex-shrink: 0;">
                        <button type="button" onclick="SeatMapEditor.selectSubsectorSeats('${sub.id}')" title="Seleccionar butacas en el lienzo" style="background: rgba(6,182,212,0.15); border: 1px solid rgba(6,182,212,0.4); color: #22D3EE; border-radius: 6px; padding: 2px 5px; font-size: 0.7rem; cursor: pointer;">🎯</button>
                        <button type="button" onclick="SeatMapEditor.openSubsectorModal('${sub.id}')" title="Editar subsector" style="background: rgba(59,130,246,0.15); border: 1px solid rgba(59,130,246,0.4); color: #60A5FA; border-radius: 6px; padding: 2px 5px; font-size: 0.7rem; cursor: pointer;">✏️</button>
                        <button type="button" onclick="SeatMapEditor.deleteSubsector('${sub.id}')" title="Quitar subsector" style="background: rgba(239,68,68,0.15); border: 1px solid rgba(239,68,68,0.4); color: #F87171; border-radius: 6px; padding: 2px 5px; font-size: 0.7rem; cursor: pointer;">🗑️</button>
                    </div>
                `;
                listEl.appendChild(row);
            });
        },

        toggleBuyerPreviewSeat: function(zoneId, seatId, zoneName, seatLabel, price, color) {
            const idx = this.buyerPreviewSelectedSeats.findIndex(bs => bs.zoneId === zoneId && bs.seatId === seatId);
            if (idx === -1) {
                this.buyerPreviewSelectedSeats.push({ zoneId, seatId, zoneName, seatLabel, price, color });
            } else {
                this.buyerPreviewSelectedSeats.splice(idx, 1);
            }
            this.render();
        },

        updateBuyerPreviewTooltipPos: function(e) {
            const tt = document.getElementById('editorBuyerTooltip');
            const vp = document.getElementById('seatMapViewport');
            if (!tt || !vp) return;
            const rect = vp.getBoundingClientRect();
            tt.style.left = `${e.clientX - rect.left}px`;
            tt.style.top = `${e.clientY - rect.top}px`;
        },

        renderBuyerPreviewOverlay: function() {
            const overlay = document.getElementById('buyerPreviewOverlay');
            const legendList = document.getElementById('buyerPreviewLegendList');
            const simCart = document.getElementById('buyerPreviewSimCart');
            if (!overlay || !legendList) return;

            if (!this.isBuyerPreview) {
                overlay.style.display = 'none';
                return;
            }

            overlay.style.display = 'block';
            const sellables = this.getSellableZones();
            if (sellables.length === 0) {
                legendList.innerHTML = '<span style="font-size: 0.72rem; color: #94A3B8;">No hay zonas comerciales configuradas.</span>';
            } else {
                legendList.innerHTML = sellables.map(sz => {
                    const c = sz.color || '#FF5500';
                    const p = (parseFloat(sz.price) || 0).toFixed(2);
                    const cap = parseInt(sz.capacity) || 0;
                    return `<span style="display: inline-flex; align-items: center; gap: 0.35rem; background: rgba(255,255,255,0.06); border: 1px solid ${c}88; border-radius: 8px; padding: 3px 8px; font-size: 0.72rem; color: #FFFFFF; font-weight: 700;">
                        <span style="width: 10px; height: 10px; border-radius: 3px; background: ${c}; display: inline-block;"></span>
                        <span>${sz.name}</span>
                        <span style="color: #94A3B8; font-weight: 600;">(${cap})</span>
                        <span style="color: #10B981; font-weight: 900;">S/ ${p}</span>
                    </span>`;
                }).join('');
            }

            if (simCart) {
                const count = this.buyerPreviewSelectedSeats.length;
                if (count === 0) {
                    simCart.innerHTML = '<span style="color: #94A3B8;">Haz clic en cualquier butaca para simular compra</span>';
                } else {
                    const total = this.buyerPreviewSelectedSeats.reduce((acc, s) => acc + (parseFloat(s.price) || 0), 0);
                    const labels = this.buyerPreviewSelectedSeats.map(s => `${s.zoneName} #${s.seatLabel}`).slice(0, 3).join(', ') + (count > 3 ? ` +${count - 3}` : '');
                    simCart.innerHTML = `<span>🪑 ${count} (${labels}) • Total: S/ ${total.toFixed(2)}</span>
                        <button type="button" onclick="SeatMapEditor.buyerPreviewSelectedSeats = []; SeatMapEditor.render();" style="background: rgba(239,68,68,0.2); border: 1px solid rgba(239,68,68,0.4); color: #F87171; border-radius: 6px; padding: 1px 6px; font-size: 0.68rem; cursor: pointer;">Limpiar</button>`;
                }
            }
        },

        setReferenceImage: function(url) {
            const input = document.getElementById('reference_image');
            const preview = document.getElementById('referencePreviewImg');
            const placeholder = document.getElementById('referencePlaceholderBox');
            const container = document.getElementById('referencePreviewContainer');

            if (input) input.value = url;
            if (preview) preview.src = url;
            if (placeholder) placeholder.style.display = url ? 'none' : 'block';
            if (container) container.style.display = url ? 'block' : 'none';

            this.updateImageBadge();
        },

        updateImageBadge: function() {
            const refImg = document.getElementById('reference_image')?.value;
            const badge = document.getElementById('mapImageStatusBadge');
            const bgImg = document.getElementById('seatMapBgImage');
            const placeholder = document.getElementById('noBgPlaceholderBadge');

            if (refImg) {
                if (badge) {
                    badge.textContent = 'Plano Cargado';
                    badge.className = 'dash-badge-custom badge-green';
                }
                if (bgImg) {
                    bgImg.src = refImg;
                    bgImg.style.display = 'block';
                }
                if (placeholder) placeholder.style.display = 'none';
            } else {
                if (badge) {
                    badge.textContent = 'Sin Plano';
                    badge.className = 'dash-badge-custom badge-orange';
                }
                if (bgImg) {
                    bgImg.style.display = 'none';
                }
                if (placeholder) placeholder.style.display = 'block';
            }
        }
    };

    function switchStep2Mode(mode, isUserClick = false) {
        window.currentStep2ZoneMode = mode;
        if (isUserClick && mode === 'standard') {
            window.userExplicitlySelectedStandardMode = true;
        } else if (isUserClick && mode === 'interactive') {
            window.userExplicitlySelectedStandardMode = false;
        }

        if (typeof SeatMapEditor !== 'undefined' && SeatMapEditor._syncTimeout) {
            clearTimeout(SeatMapEditor._syncTimeout);
            SeatMapEditor._syncTimeout = null;
        }

        const btnStandard = document.getElementById('btnStep2ModeStandard');
        const btnInteractive = document.getElementById('btnStep2ModeInteractive');
        const standardContainer = document.getElementById('step2StandardContainer');
        const interactiveContainer = document.getElementById('step2InteractiveContainer');
        const unifiedQuotaSection = document.getElementById('unifiedQuotaDistributionSection');
        const aforoTotalContainer = document.getElementById('aforoTotalEstimadoContainer');

        if (unifiedQuotaSection) unifiedQuotaSection.style.display = 'block';
        if (aforoTotalContainer) aforoTotalContainer.style.display = 'flex';

        if (mode === 'standard') {
            if (btnStandard) btnStandard.classList.add('active');
            if (btnInteractive) btnInteractive.classList.remove('active');
            if (standardContainer) standardContainer.style.display = 'block';
            if (interactiveContainer) interactiveContainer.style.display = 'none';
            SeatMapEditor.syncToStandardTable();
            if (typeof syncQuotaSplitTable === 'function') {
                syncQuotaSplitTable();
            } else if (typeof syncCourtesyZonesTable === 'function') {
                syncCourtesyZonesTable();
            }
            if (typeof recalculateTotalCapacity === 'function') {
                recalculateTotalCapacity();
            }
        } else {
            if (btnInteractive) btnInteractive.classList.add('active');
            if (btnStandard) btnStandard.classList.remove('active');
            if (standardContainer) standardContainer.style.display = 'none';
            if (interactiveContainer) interactiveContainer.style.display = 'block';
            SeatMapEditor.syncFromStandardTable();
            SeatMapEditor.updateImageBadge();
            SeatMapEditor.render();
            if (typeof syncQuotaSplitTable === 'function') {
                syncQuotaSplitTable();
            } else if (typeof syncCourtesyZonesTable === 'function') {
                syncCourtesyZonesTable();
            }
            if (typeof recalculateTotalCapacity === 'function') {
                recalculateTotalCapacity();
            }
        }
    }

    // Auto-inicializar cuando cargue el script
    if (document.readyState === 'complete' || document.readyState === 'interactive') {
        SeatMapEditor.init();
    } else {
        document.addEventListener('DOMContentLoaded', () => SeatMapEditor.init());
    }
</script>
