<script>
    import { Building2, ChevronDown, ChevronUp } from '@lucide/svelte';

    let {
        visits = [],
        onSelectVisit,
        onStatusChange,
        statusColor
    } = $props();

    const columns = [
        { key: 'Draft', label: 'Draft', dot: 'bg-slate-400' },
        { key: 'Planned', label: 'Planned', dot: 'bg-indigo-500' },
        { key: 'Confirmed', label: 'Confirmed', dot: 'bg-blue-500' },
        { key: 'Completed', label: 'Completed', dot: 'bg-emerald-500' }
    ];

    const allStatuses = ['Draft', 'Planned', 'Confirmed', 'Completed', 'Cancelled'];
    const INITIAL_VISIBLE = 12;

    let draggedVisit = $state(null);
    let dragOverColumn = $state(null);
    let expandedCols = $state({});

    function toggleExpand(colKey) {
        expandedCols = { ...expandedCols, [colKey]: !expandedCols[colKey] };
    }

    function handleDragStart(e, visit) {
        draggedVisit = visit;
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', String(visit.id));
    }

    function handleDragOver(e, columnKey) {
        if (!draggedVisit) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        dragOverColumn = columnKey;
    }

    function handleDragLeave(columnKey) {
        if (dragOverColumn === columnKey) {
            dragOverColumn = null;
        }
    }

    function handleDrop(e, targetStatus) {
        e.preventDefault();
        dragOverColumn = null;

        if (!draggedVisit) return;
        const visit = draggedVisit;
        draggedVisit = null;

        if (visit.status !== targetStatus && onStatusChange) {
            onStatusChange(visit, targetStatus);
        }
    }

    function handleDragEnd() {
        draggedVisit = null;
        dragOverColumn = null;
    }
</script>

<div class="flex overflow-x-auto snap-x snap-mandatory gap-3 pb-2 lg:grid lg:grid-cols-4 lg:gap-3.5 lg:overflow-visible lg:pb-0 flex-1 items-stretch">
    {#each columns as col}
        {@const statusVisits = visits.filter(v => v.status === col.key)}
        {@const isExpanded = !!expandedCols[col.key]}
        {@const visibleVisits = isExpanded ? statusVisits : statusVisits.slice(0, INITIAL_VISIBLE)}
        {@const hiddenCount = Math.max(0, statusVisits.length - visibleVisits.length)}
        {@const isDropTarget = dragOverColumn === col.key && draggedVisit?.status !== col.key}
        <div
            role="region"
            aria-label="Kolom {col.label}"
            ondragover={(e) => handleDragOver(e, col.key)}
            ondragleave={() => handleDragLeave(col.key)}
            ondrop={(e) => handleDrop(e, col.key)}
            class="min-w-[270px] sm:min-w-[290px] lg:min-w-0 snap-start rounded-xl border flex flex-col max-h-[calc(100vh-275px)] min-h-[340px] transition-colors {isDropTarget ? 'bg-blue-50/70 border-blue-400 ring-2 ring-blue-300/60' : 'bg-slate-100/75 border-slate-200/80'}"
        >
            <!-- Sticky Column Header -->
            <div class="sticky top-0 z-10 flex items-center justify-between px-3 py-2.5 border-b border-slate-200/70 rounded-t-xl {isDropTarget ? 'bg-blue-50/90' : 'bg-slate-100/95'} backdrop-blur-xs shrink-0">
                <div class="flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full {col.dot}"></span>
                    <span class="text-xs font-semibold text-slate-800">{col.label}</span>
                    <span class="text-[11px] px-1.5 py-0.2 rounded-full bg-white border border-slate-200/80 text-slate-700 font-bold">
                        {statusVisits.length}
                    </span>
                </div>
            </div>

            <!-- Scrollable Card Stack -->
            <div class="p-2 flex flex-col gap-1.5 overflow-y-auto overscroll-contain flex-1">
                {#each visibleVisits as visit (visit.id)}
                    <div
                        role="button"
                        tabindex="0"
                        draggable="true"
                        ondragstart={(e) => handleDragStart(e, visit)}
                        ondragend={handleDragEnd}
                        onclick={() => onSelectVisit(visit)}
                        onkeydown={(e) => e.key === 'Enter' && onSelectVisit(visit)}
                        title="Klik untuk detail atau seret kartu untuk ubah status"
                        class="bg-white border border-slate-200/90 rounded-lg px-3 py-2.5 shadow-2xs hover:border-slate-300 hover:shadow-xs transition-all cursor-grab active:cursor-grabbing flex flex-col gap-1.5 {draggedVisit?.id === visit.id ? 'opacity-40' : ''}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-mono text-slate-400">{visit.visit_code}</span>
                            <div class="flex items-center gap-1.5">
                                <span class="text-[10px] text-slate-400">{visit.visit_date}</span>
                                <span class="text-[10px] font-semibold px-1.5 py-0.2 rounded bg-slate-100 text-slate-600">
                                    {visit.primary_sales_user?.initial || visit.primary_sales_user?.name?.slice(0, 3)?.toUpperCase() || 'SLS'}
                                </span>
                            </div>
                        </div>

                        <h4 class="text-xs font-semibold text-slate-900 leading-snug line-clamp-1">
                            {visit.title}
                        </h4>

                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5 text-[11px] text-slate-500 min-w-0">
                                <Building2 class="w-3 h-3 shrink-0 text-slate-400" />
                                <span class="truncate">{visit.customer_name_snapshot}</span>
                            </div>

                            <!-- Mobile/Tablet Touch Status Switcher -->
                            <div role="presentation" class="lg:hidden shrink-0" onclick={(e) => e.stopPropagation()} onkeydown={(e) => e.stopPropagation()}>
                                <select
                                    value={visit.status}
                                    aria-label="Pindah status {visit.visit_code}"
                                    onchange={(e) => {
                                        const nextVal = e.currentTarget.value;
                                        if (nextVal && nextVal !== visit.status) {
                                            onStatusChange?.(visit, nextVal);
                                            e.currentTarget.value = visit.status;
                                        }
                                    }}
                                    class="text-[10px] px-1.5 py-0.5 rounded font-medium border outline-none cursor-pointer {statusColor(visit.status)}"
                                >
                                    {#each allStatuses as st}
                                        <option value={st} class="bg-white text-slate-800">{st}</option>
                                    {/each}
                                </select>
                            </div>
                        </div>
                    </div>
                {:else}
                    <div class="my-auto p-6 text-center text-xs text-slate-400 border border-dashed border-slate-200 rounded-lg">
                        Seret visit ke sini
                    </div>
                {/each}

                {#if hiddenCount > 0}
                    <button
                        type="button"
                        onclick={() => toggleExpand(col.key)}
                        class="w-full py-1.5 px-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-[11px] font-medium text-slate-600 flex items-center justify-center gap-1 transition-colors cursor-pointer"
                    >
                        <ChevronDown class="w-3.5 h-3.5" />
                        <span>Tampilkan {hiddenCount} lainnya</span>
                    </button>
                {:else if isExpanded && statusVisits.length > INITIAL_VISIBLE}
                    <button
                        type="button"
                        onclick={() => toggleExpand(col.key)}
                        class="w-full py-1.5 px-2.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-[11px] font-medium text-slate-600 flex items-center justify-center gap-1 transition-colors cursor-pointer"
                    >
                        <ChevronUp class="w-3.5 h-3.5" />
                        <span>Ringkas tampilan</span>
                    </button>
                {/if}
            </div>
        </div>
    {/each}
</div>