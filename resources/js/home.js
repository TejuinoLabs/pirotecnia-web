const availability = document.querySelector('[data-home-availability]');
if (availability) {
    const date = availability.querySelector('[name=date]');
    const result = availability.querySelector('[data-home-date-result]');
    const request = availability.querySelector('[data-home-date-request]');
    const submit = availability.querySelector('[type=submit]');
    let controller, querying = '';
    function reset() { controller?.abort(); controller = null; querying = ''; submit.disabled = false; submit.textContent = 'Consultar disponibilidad'; result.hidden = true; delete result.dataset.state; request.hidden = true; availability.removeAttribute('aria-busy'); }
    date.addEventListener('change', reset);
    availability.addEventListener('submit', async event => {
        event.preventDefault();
        if (!availability.reportValidity() || querying === date.value) return;
        controller?.abort(); const current = new AbortController(); controller = current;
        const selected = date.value; querying = selected;
        result.hidden = false; result.textContent = 'Consultando la fecha…'; request.hidden = true;
        submit.disabled = true; availability.setAttribute('aria-busy','true');
        const timeout = setTimeout(() => current.abort(), 15000);
        try {
            const url = new URL(availability.dataset.endpoint,location.href); url.searchParams.set('month',selected.slice(0,7));
            const response = await fetch(url,{headers:{Accept:'application/json'},signal:current.signal});
            if(!response.ok)throw Error('availability');
            const json=await response.json(); if(controller!==current)return;
            const day=json.data?.[selected];
            if(!day||!['green','yellow','red','gray'].includes(day.state))throw Error('unavailable');
            result.textContent=`${new Date(selected+'T12:00:00').toLocaleDateString('es-MX',{dateStyle:'long'})}: ${day.label}. La consulta no confirma ni reserva la fecha.`;
            result.dataset.state=day.state;
            if(day.state!=='gray'){request.href='/organiza-tu-evento?'+new URLSearchParams({date:selected});request.hidden=false;}
        } catch(error) {
            if(controller!==current)return;
            result.textContent='No pudimos consultar esta fecha. Revisa tu conexión y vuelve a intentar, o abre el calendario completo.';
            delete result.dataset.state;
        } finally {
            clearTimeout(timeout);
            if(controller===current){submit.disabled=false;availability.removeAttribute('aria-busy');querying='';}
        }
    });
}
