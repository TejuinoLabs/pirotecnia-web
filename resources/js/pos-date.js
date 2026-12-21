export const POS_TIME_ZONE = 'America/Mexico_City';

export function posToday(date = new Date()) {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: POS_TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit',
    }).formatToParts(date);
    const value = type => parts.find(part => part.type === type).value;
    return `${value('year')}-${value('month')}-${value('day')}`;
}
