        <details class="admin-section" open>
            <summary>Evaluaciones y límites · últimos 30 días</summary>
            <p>Son evaluaciones estimadas y simulaciones; una persona puede aparecer en varias consultas. No representan
                ventas ni clientes únicos. Las condiciones fallidas y los límites agotados se distinguen del canje
                confirmado.</p><x-panel.data-table label="Diagnóstico de elegibilidad">
                <thead>
                    <tr>
                        <th>Promoción</th>
                        <th>Origen</th>
                        <th>Resultado</th>
                        <th>Motivo</th>
                        <th>Evaluaciones</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($diagnostics as $diagnostic)
                        <tr>
                            <th>{{ $diagnostic->name }}</th>
                            <td>{{ $diagnostic->stage === 'simulation' ? 'Simulador autorizado' : 'Carrito público' }}</td>
                            <td>{{ $diagnostic->passed ? 'Elegible (estimado)' : 'No elegible' }}</td>
                            <td>{{ $diagnostic->reason }}</td>
                            <td>{{ $diagnostic->evaluations }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-panel.data-table>
        </details>
        <details class="admin-section" open>
            <summary>Historial de usos y resultados</summary><x-panel.data-table label="Usos de promociones">
                <thead>
                    <tr>
                        <th>Promoción</th>
                        <th>Venta</th>
                        <th>Estado</th>
                        <th>Canal</th>
                        <th>Ahorro</th>
                        <th>Fecha</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($redemptions as $use)
                        <tr>
                            <th>{{ $use->name }} · v{{ $use->version }}</th>
                            <td>{{ $use->sale_id }}</td>
                            <td>{{ $use->status === 'confirmed' ? 'Confirmado' : 'Cancelado' }}</td>
                            <td>{{ $use->channel === 'online' ? 'En línea' : 'POS' }}</td>
                            <td>${{ number_format($use->discount_cents / 100, 2) }}</td>
                            <td>{{ $use->created_at }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-panel.data-table>{{ $redemptions->links() }}
        </details>
