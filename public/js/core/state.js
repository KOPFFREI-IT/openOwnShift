/**
 * Core: state of the planner view
 */
export const smartShiftsState = {
    currentView: 'day', // 'day' or 'week'
    weekLayout: 'horizontal', // 'horizontal' (default) or 'vertical', week view only
    currentDate: new Date(), // for the day view
    selectedAreaIds: [], // empty = all areas
    filterUnderstaffed: false,
    filterNoLead: false,
    filterConflict: false, // only shifts with absence conflicts
    poolCache: { we: {}, nacht: {} } // weekend and night pool per area { areaId: [...members] }
};
