'use strict';

/** Texto del plan para mostrar en un mensaje efímero (máx. `max` caracteres). */
function describirPlan(plan, max = 1800) {
    const lineas = [];
    if (plan.resumen) lineas.push(`_${plan.resumen}_`, '');
    lineas.push(`**Roles (${plan.roles.length})**`);
    for (const r of plan.roles) lineas.push(`• ${r.borrar === true ? '🗑️ BORRAR ' : ''}${r.nombre}${r.color ? ` ${r.color}` : ''}`);
    lineas.push('', `**Categorías (${plan.categorias.length})**`);
    for (const c of plan.categorias) {
        lineas.push(`📁 ${c.borrar === true ? '🗑️ BORRAR ' : ''}${c.nombre}`);
        for (const x of c.canales) lineas.push(`   ${x.tipo === 'voz' ? '🔊' : x.tipo === 'anuncios' ? '📢' : '#'} ${x.borrar === true ? '🗑️ BORRAR ' : ''}${x.nombre}`);
    }
    const t = lineas.join('\n');
    return t.length > max ? t.slice(0, max - 40) + '\n… (plan recortado, completo al aplicar)' : t;
}

module.exports = { describirPlan };
