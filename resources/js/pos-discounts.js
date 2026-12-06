const cents=v=>{const s=String(v??'0');if(!/^\d{1,9}(?:\.\d{1,2})?$/.test(s))return 0n;const [a,b='']=s.split('.');return BigInt(a)*100n+BigInt(b.padEnd(2,'0'));};
export function discountSummary(lines,rules={}){
 const gross=lines.map(l=>l.price_pending?0n:cents(l.unit_price)*BigInt(l.count)),discount=gross.map(()=>0n);
 const value=(r,amount,count)=>!r?0n:r.type==='bonus'?amount:r.type==='percent'?amount*cents(r.value)/10000n:r.type==='quantity'?amount*cents(r.value)/(BigInt(count)*100n):cents(r.value);
 lines.forEach((l,i)=>{const d=value(rules.lines?.[l.line_uuid],gross[i],l.count);discount[i]=d>gross[i]?gross[i]:d;});
 const remaining=gross.map((n,i)=>n-discount[i]),total=remaining.reduce((a,b)=>a+b,0n);
 if(rules.total){const all=Array.isArray(rules.total)?rules.total:[rules.total];for(const rule of all){const current=remaining.reduce((a,b)=>a+b,0n);if(current<=0n)continue;let amount=value(rule,current,1);if(amount>current)amount=current;let applied=0n;remaining.forEach((n,i)=>{const part=amount*n/current;discount[i]+=part;remaining[i]-=part;applied+=part;});let rest=amount-applied;for(let i=0;i<remaining.length&&rest>0n;i++)if(remaining[i]>0n){remaining[i]--;discount[i]++;rest--;}}}

 return {gross,discount,net:remaining,total:remaining.reduce((a,b)=>a+b,0n)};
}
