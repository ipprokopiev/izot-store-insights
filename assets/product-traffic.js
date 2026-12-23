(function () {
	'use strict';
	window.SIProductTraffic = function (root, cfg, request) {
		const tr = (bg,en) => /^bg/i.test(cfg.locale) ? bg : en;
		const selection = new Map();
		const key = 'izot_traffic_' + (cfg.scope || cfg.url) + '_' + cfg.user;
		const title = tr('Трафик по продукти','Product traffic');
		const views = tr('Преглеждания','Views'), entries = tr('Влизания от търсачки','Organic entries');
		const placeholder = tr('Име или SKU (поне 2 знака)','Name or SKU (at least 2 characters)');
		const error = tr('Грешка при зареждане. Опитай пак.','Loading failed. Try again.');
		root.classList.add('iz-traffic');
		root.innerHTML = (cfg.url ? '<h2>'+title+'</h2>' : '') +
			'<p>'+tr('Избери до 25 продукта. Влизане се брои, когато посещението от органично търсене започва на страницата на продукта.','Choose up to 25 products. Organic entries count sessions starting on the product page from unpaid search.')+'</p>'+
			'<input type="search" maxlength="150" aria-label="'+placeholder+'" placeholder="'+placeholder+'">'+
			'<div class="it-results"></div><div class="it-picked"></div>'+
			'<div class="it-range"><label>'+tr('От','From')+'<input type="date" required></label><label>'+tr('До','To')+'<input type="date" required></label></div>'+
			'<button type="button" class="it-run">'+tr('Покажи справката','Run report')+'</button>'+
			'<p role="status"></p><div class="it-report"></div>';
		const find = s=>root.querySelector(s);
		const search=find('input'), results=find('.it-results'), picked=find('.it-picked'), run=find('.it-run');
		const status=find('[role=status]'), report=find('.it-report');
		const [from,to]=root.querySelectorAll('input[type=date]');
		const today=cfg.today || new Date().toISOString().slice(0,10);
		const start=new Date(today+'T00:00:00Z');
		start.setUTCDate(start.getUTCDate()-29);
		from.value=start.toISOString().slice(0,10);
		to.value=today;
		from.max=to.max=today;
		let serial=0, query=0, timer;
		function button(parent,text,fn) {
			const b=document.createElement('button');
			b.type='button'; b.textContent=text; b.onclick=fn;
			parent.appendChild(b);
		}
		function label(p) { return p.name+' · '+(p.sku || '#'+p.id); }
		function reset() {
			serial++;
			report.replaceChildren();
			status.textContent='';
			run.disabled=!selection.size;
			picked.replaceChildren();
			selection.forEach(p=>button(picked,label(p)+' ×',()=>{selection.delete(p.id);reset();}));
			try { localStorage.setItem(key,JSON.stringify([...selection.values()])); } catch(ignore) {}
		}
		try {
			const saved=JSON.parse(localStorage.getItem(key)||'[]');
			saved.slice(0,25).forEach(p=>{if(Number.isInteger(p.id))selection.set(p.id,p);});
		} catch(ignore) {}
		reset();
		from.onchange=to.onchange=reset;
		search.oninput=()=>{
			clearTimeout(timer);
			const current=++query, q=search.value.trim();
			results.replaceChildren();
			if(q.length<2)return;
			timer=setTimeout(async()=>{
				try {
					const list=await request({q});
					if(current!==query)return;
					for(const p of list) {
						if(selection.has(p.id))continue;
						button(results,'+ '+label(p),()=>{
							if(selection.size>=25){status.textContent=tr('Максимум 25 продукта','Maximum 25 products');return;}
							selection.set(p.id,p);
							search.value=''; results.replaceChildren(); reset(); search.focus();
						});
					}
					if(!results.childElementCount)results.textContent=tr('Няма други съвпадения','No other matches');
				} catch(e){if(current===query)results.textContent=error;}
			},350);
		};
		function draw(rows) {
			const table=document.createElement('table');
			const headings=[tr('Продукт','Product'),views,entries,tr('Добавяния в количка','Cart additions'),tr('Поръчки','Orders')];
			function row(parent,tag,values) {
				const line=parent.insertRow();
				values.forEach((v,i)=>{
					const cell=document.createElement(tag);
					cell.textContent=typeof v==='number'?v.toLocaleString(cfg.locale.replace('_','-')):v;
					if(i)cell.dataset.label=headings[i];
					line.appendChild(cell);
				});
			}
			row(table.createTHead(),'th',headings);
			const body=table.createTBody();
			let count=0,total=0,adds=0,orders=0;
			rows.forEach(p=>{
				row(body,'td',[label(p),p.views,p.entries,p.adds,p.orders]);
				count+=p.views;total+=p.entries;adds+=p.adds;orders+=p.orders;
			});
			row(table.createTFoot(),'th',[tr('Общо','Total'),count,total,adds,orders]);
			const note=document.createElement('p');
			note.textContent=tr('Добавянията са действия, независимо от броя бройки. Поръчките се броят по веднъж за продукт. При два избрани продукта в една поръчка сборът е 2.','Cart additions count actions regardless of quantity. Each order counts once per product. One order with two selected products contributes 2 to the total.');
			report.replaceChildren(table,note);
		}
		run.onclick=async()=>{
			if(!from.reportValidity()||!to.reportValidity())return;
			if(from.value>to.value){status.textContent=tr('Провери датите','Check dates');return;}
			const current=++serial;
			run.disabled=true;
			report.replaceChildren();
			status.textContent=tr('Зареждане…','Loading…');
			try {
				const rows=await request({ids:[...selection.keys()].join(','),from:from.value,to:to.value});
				if(current!==serial)return;
				status.textContent=rows.length===selection.size?'':tr('Липсващи продукти са пропуснати.','Unavailable products omitted.');
				if(rows.length)draw(rows);
			} catch(e){if(current===serial)status.textContent=error;}
			finally {if(current===serial)run.disabled=false;}
		};
	};
	const cfg=window.SI_TRAFFIC, root=document.getElementById('si-product-traffic');
	if(cfg && root)window.SIProductTraffic(root,cfg,async params=>{
		const url=new URL(cfg.url,location.href);
		Object.keys(params).forEach(k=>url.searchParams.set(k,params[k]));
		const response=await fetch(url,{headers:{'X-WP-Nonce':cfg.nonce},cache:'no-store',credentials:'same-origin'});
		if(!response.ok)throw Error();
		return response.json();
	});
})();
