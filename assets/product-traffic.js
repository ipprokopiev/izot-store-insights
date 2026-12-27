(function () {
	'use strict';
	const excelURL=new URL('vendor/exceljs.min.js',document.currentScript.src).href;
	async function exportXlsx(headers,records,currency,date){
		if(!window.ExcelJS)await new Promise((resolve,reject)=>{
			const script=document.createElement('script');
			script.onload=resolve;script.onerror=reject;script.src=excelURL;
			document.head.append(script);
		});
		const book=new window.ExcelJS.Workbook();
		const sheet=book.addWorksheet('Products',{views:[{state:'frozen',xSplit:2,ySplit:1}]});
		headers[6]+=' '+currency;
		sheet.addRow(headers);sheet.addRows(records);
		sheet.autoFilter='A1:K1';
		sheet.columns.forEach((col,i)=>{
			col.width=[29,44,22,28,18,16,20,18,28,24,24][i];
			if(i===6)col.numFmt='#,##0.00';
			if(i>=7&&i<=9)col.numFmt='0.00%';
		});
		sheet.getRow(1).height=26;
		sheet.getRow(1).eachCell(cell=>{
			cell.font={bold:true,color:{argb:'FFFFFFFF'}};
			cell.fill={type:'pattern',pattern:'solid',fgColor:{argb:'FF126864'}};
			cell.alignment={vertical:'middle'};
		});
		const file=new Blob([await book.xlsx.writeBuffer()],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'});
		const link=document.createElement('a');
		link.href=URL.createObjectURL(file);link.download='products-'+date+'.xlsx';
		link.click();setTimeout(()=>URL.revokeObjectURL(link.href),60000);
	}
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
			'<details><summary>'+tr('Моите групи','My groups')+'</summary><div class="it-range">'+
			'<label>'+tr('Запазени групи','Saved groups')+'<select class="it-groups"><option value="">'+tr('Нова група','New group')+'</option></select></label>'+
			'<label>'+tr('Име на групата','Group name')+'<input class="it-name" maxlength="45"></label>'+
			'<button type="button" class="it-save">'+tr('Запази','Save')+'</button><button type="button" class="it-delete">'+tr('Изтрий','Delete')+'</button></div></details>'+
			'<div class="it-range"><label>'+tr('Категория','Category')+'<select class="it-category"><option value="">'+tr('Всички','All')+'</option></select></label>'+
			'<label>'+tr('Производител','Manufacturer')+'<select class="it-brand"><option value="">'+tr('Всички','All')+'</option></select></label></div>'+
			'<input type="search" maxlength="150" aria-label="'+placeholder+'" placeholder="'+placeholder+'">'+
			'<div class="it-results"></div><div class="it-picked"></div>'+
			'<div class="it-range"><label>'+tr('От','From')+'<input type="date" required></label><label>'+tr('До','To')+'<input type="date" required></label></div>'+
			'<label class="it-check"><input class="it-compare" type="checkbox">'+tr('Сравни с друг период','Compare periods')+'</label>'+
			'<div hidden class="it-range it-prev"><label>'+tr('Сравнение от','Compare from')+'<input type="date" required></label><label>'+tr('До','To')+'<input type="date" required></label></div>'+
			'<button type="button" class="it-run">'+tr('Покажи справката','Run report')+'</button>'+
			'<p role="status"></p><div class="it-report"></div>';
		const find = s=>root.querySelector(s);
		const search=find('input[type=search]'), results=find('.it-results'), picked=find('.it-picked'), run=find('.it-run');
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
		const groups=find('.it-groups'), name=find('.it-name'), save=find('.it-save'), del=find('.it-delete');
		const category=find('.it-category'), brand=find('.it-brand');
		const compare=find('.it-compare'), previous=find('.it-prev');
		const [a,b]=previous.querySelectorAll('input');
		a.max=b.max=today;
		function prior(){
			if(from.value && to.value && from.value<=to.value){
				b.valueAsNumber=from.valueAsNumber-86400000;
				a.valueAsNumber=b.valueAsNumber-(to.valueAsNumber-from.valueAsNumber);
			}
			reset();
		}
		from.onchange=to.onchange=prior;
		a.onchange=b.onchange=reset;
		compare.onchange=()=>{previous.hidden=!compare.checked;prior();};
		function fill(select,list){
			for(const item of list||[])select.add(new Option(item.label,item.value));
		}
		request({mode:'options'}).then(data=>{
			fill(category,data.categories);fill(brand,data.brands);
			brand.disabled=!data.brands?.length;
		}).catch(()=>{status.textContent=error;});
		let saved=[];
		async function sync(body){
			groups.disabled=save.disabled=del.disabled=true;
			try{
				saved=await request({},true,body);
				groups.length=1;
				saved.forEach(g=>groups.add(new Option(g.name,g.name)));
				if(body){
					name.value=groups.value=body.op==='delete'?'':body.name;
					status.textContent=tr('Групите са обновени.','Groups updated.');
				}
			}catch(e){status.textContent=error;}
			finally{groups.disabled=save.disabled=del.disabled=false;}
		}
		sync();
		save.onclick=()=>{
			if(!selection.size || !name.value.trim()){status.textContent=tr('Избери продукти и въведи име.','Choose products and enter a name.');return;}
			if(saved.some(g=>g.name===name.value.trim())&&!confirm(tr('Да заменя ли групата?','Replace group?')))return;
			sync({name:name.value.trim(),ids:[...selection.keys()].join(',')});
		};
		del.onclick=()=>{
			if(groups.value && confirm(tr('Изтриване на група ','Delete group ')+groups.value+'?'))sync({op:'delete',name:groups.value});
		};
		groups.onchange=async()=>{
			const group=saved.find(g=>g.name===groups.value);
			name.value=groups.value;
			const current=++serial;
			if(!group){selection.clear();reset();return;}
			run.disabled=true;
			try{
				const list=await request({mode:'resolve',ids:group.ids.join(',')});
				if(current!==serial)return;
				selection.clear();list.forEach(p=>selection.set(p.id,p));reset();
				if(list.length!==group.ids.length)status.textContent=tr('Има недостъпни продукти.','Some products are unavailable.');
			}catch(e){if(current===serial){reset();status.textContent=error;}}
		};
		category.onchange=brand.onchange=()=>search.oninput();

		search.oninput=()=>{
			clearTimeout(timer);
			const current=++query, q=search.value.trim();
			results.replaceChildren();
			if(q.length<2 && (q || (!category.value&&!brand.value)))return;
			timer=setTimeout(async()=>{
				try {
					const list=await request({q,mode:'search',category:category.value,brand:brand.value});
					if(current!==query)return;
					for(const p of list) {
						if(selection.has(p.id))continue;
						button(results,'+ '+label(p),()=>{
							if(selection.size>=25){status.textContent=tr('Максимум 25 продукта','Maximum 25 products');return;}
							selection.set(p.id,p);
							search.value=''; results.replaceChildren(); reset(); if(category.value||brand.value)search.oninput();else search.focus();
						});
					}
					if(!results.childElementCount)results.textContent=tr('Няма други съвпадения','No other matches');
				} catch(e){if(current===query)results.textContent=error;}
			},350);
		};
		const locale=(cfg.locale||'en').replace('_','-').split('-').slice(0,2).join('-');
		const headings=[tr('Продукт','Product'),views,entries,tr('Добавяния','Adds'),tr('Поръчки','Orders'),tr('Оборот','Revenue'),tr('Конверсия','Conversion'),tr('Добавяния / прегледи','Adds / views'),tr('След добавяне','After adding')];
		const metrics=['views','entries','adds','orders','revenue','adders','buyers'];
		const ratio=(n,d)=>d?n/d:null;
		function values(p){
			return [label(p),p.views,p.entries,p.adds,p.orders,p.revenue,ratio(p.orders,p.views),ratio(p.adds,p.views),ratio(p.buyers,p.adders)];
		}
		function draw(rows,other){
			const currency=rows[0].currency||'';
			const money=new Intl.NumberFormat(locale,{minimumFractionDigits:2,maximumFractionDigits:2});
			const percent=new Intl.NumberFormat(locale,{style:'percent',maximumFractionDigits:2});
			const periods=[from.value+' – '+to.value,a.value+' – '+b.value];
			report.innerHTML='<div class="it-range"><label>'+tr('Минимум прегледи','Minimum views')+'<input type="number" value="100" min="1"></label>'+
				'<label>'+tr('Конверсия под (%)','Conversion below (%)')+'<input type="number" value="1" min="0" step="any"></label>'+
				'<button class="it-export" type="button">Excel ↓</button></div><p class="it-alert" aria-live="polite"></p>'+
				'<div class="it-grid"></div><div class="it-chart"><div class="it-range"><label>'+headings[0]+'<select></select></label>'+
				'<label>'+tr('Показател','Metric')+'<select></select></label></div><div class="it-bars"></div><p></p></div>';
			const [minimum,limit]=report.querySelectorAll('input');
			const weak=p=>p.views>=Math.max(1,+minimum.value)&&100*p.orders/p.views<+limit.value;
			const sets=other?[rows,other]:[rows];
			const records=[];
			const baseline=new Map((other||[]).map(p=>[p.id,values(p)]));
			const signed=new Intl.NumberFormat(locale,{signDisplay:'exceptZero',maximumFractionDigits:2});
			function render(){
				records.length=0;
				const grid=find('.it-grid');
				grid.replaceChildren();
				const flagged=rows.filter(weak);
				find('.it-alert').textContent=tr('Много прегледи и ниска конверсия','High views and low conversion')+' · '+flagged.length+(flagged.length?' — '+flagged.map(label).join(', '):'');
				for(const [index,list] of sets.entries()){
					const table=document.createElement('table');
					table.createCaption().textContent=(index?tr('Сравнение · ','Comparison · '):'')+periods[index];
					function line(parent,tag,data,flag,prior){
						const row=parent.insertRow();
						if(flag)row.className='it-weak';
						data.forEach((v,i)=>{
							const cell=document.createElement(tag);
							cell.textContent=v==null?'—':typeof v!=='number'?v:i>5?percent.format(v):i===5?money.format(v):v.toLocaleString(locale);
							if(i)cell.dataset.label=cols[i];
							if(i&&prior&&prior[i]!=null&&v!=null){
								const delta=document.createElement('small');
								delta.textContent='Δ '+signed.format((v-prior[i])*(i>5?100:1))+(i>5?tr(' п.п.',' pp'):'');
								cell.append(delta);
							}
							row.appendChild(cell);
						});
					}
					const cols=headings.slice();cols[5]+=' '+currency;
					line(table.createTHead(),'th',cols);
					const body=table.createTBody(), total={};
					for(const key of metrics)total[key]=0;
					for(const p of list){
						const data=values(p);
						line(body,'td',data,weak(p),index?null:baseline.get(p.id));
						records.push([periods[index],...data,weak(p)?tr('Да','Yes'):'']);
						for(const key of metrics)total[key]+=p[key]||0;
					}
					const data=values(total);data[0]=tr('Общо','Total');
					line(table.createTFoot(),'th',data);
					grid.append(table);
				}
			}
			minimum.oninput=limit.oninput=render;render();
			const [product,metric]=report.querySelectorAll('select');
			rows.forEach(p=>product.add(new Option(label(p),p.id)));
			metrics.slice(0,5).forEach((key,i)=>metric.add(new Option(headings[i+1],key)));
			function graph(){
				const p=rows.find(p=>String(p.id)===product.value);
				const points=Object.entries(p.series||{});
				const bars=find('.it-bars'), note=find('.it-chart p');
				bars.replaceChildren();
				const key=metric.value;
				const max=Math.max(0,...points.map(([,v])=>v[key]));
				points.forEach(([date,v],i)=>{
					const bar=document.createElement('button');
					bar.type='button';
					const end=points[i+1]?new Date(Date.parse(points[i+1][0])-86400000).toISOString().slice(0,10):to.value;
					bar.title=date+(date===end?'':' – '+end)+' · '+(key==='revenue'?money.format(v[key])+' '+currency:v[key]);
					bar.setAttribute('aria-label',bar.title);
					bar.style.setProperty('--height',(max?100*v[key]/max:0)+'%');
					bar.onfocus=bar.onclick=bar.onmouseenter=()=>{note.textContent=bar.title;};
					bars.append(bar);
				});
				note.textContent=periods[0]+' · '+tr('Максимум','Peak')+' '+(key==='revenue'?money.format(max)+' '+currency:max);
			}
			product.onchange=metric.onchange=graph;graph();
			const note=document.createElement('p');
			note.textContent=tr('Конверсия = поръчки / преглеждания. Добавянията са действия. Последният процент е делът на проследените посетители, добавили продукта и после поръчали същия продукт в периода. Несвързани покупки може да липсват. Общите стойности са сбор по продукти. Оборотът включва само валутата на магазина след отстъпки, без данъци и доставка, без корекция за частични възстановявания.','Conversion = orders / views. Adds count actions. The last rate counts tracked adders who then ordered that product within the period. Unlinked purchases may be missing. Totals sum across products. Revenue is in shop currency only after discounts, excluding tax and shipping, before partial refunds.');
			if(other)note.textContent=tr('Δ е разликата спрямо втория период. За процентите е в процентни пункта. ','Δ is the change from the second period, in percentage points for rates. ')+note.textContent;
			report.append(note);
			const download=find('.it-export');
			download.onclick=async()=>{
				download.disabled=true;
				try{await exportXlsx([tr('Период','Period'),...headings,tr('Ниска конверсия','Low conversion')],records.slice(),currency,from.value);}
				catch(e){status.textContent=tr('Неуспешен експорт.','Export failed.');}
				finally{download.disabled=false;}
			};
		}
		run.onclick=async()=>{
			if(!from.reportValidity()||!to.reportValidity())return;
			if(compare.checked&&(!a.reportValidity()||!b.reportValidity()))return;
			if(from.value>to.value||(compare.checked&&a.value>b.value)){status.textContent=tr('Провери датите','Check dates');return;}
			const current=++serial;
			run.disabled=true;
			report.replaceChildren();
			status.textContent=tr('Зареждане…','Loading…');
			try {
				const fetchRange=(x,y)=>request({ids:[...selection.keys()].join(','),from:x.value,to:y.value});
				const [rows,other]=await Promise.all([fetchRange(from,to),compare.checked?fetchRange(a,b):null]);
				if(current!==serial)return;
				status.textContent=rows.length===selection.size?'':tr('Липсващи продукти са пропуснати.','Unavailable products omitted.');
				if(rows.length)draw(rows,other);
			} catch(e){if(current===serial)status.textContent=error;}
			finally {if(current===serial)run.disabled=false;}
		};
	};
	const cfg=window.SI_TRAFFIC, root=document.getElementById('si-product-traffic');
	if(cfg && root)window.SIProductTraffic(root,cfg,async (params,group,body)=>{
		const url=new URL(group?cfg.url.replace('product-traffic','product-groups'):cfg.url,location.href);
		Object.keys(params).forEach(k=>url.searchParams.set(k,params[k]));
		const response=await fetch(url,{method:body?'POST':'GET',body:JSON.stringify(body),headers:{'Content-Type':'application/json','X-WP-Nonce':cfg.nonce},cache:'no-store',credentials:'same-origin'});
		if(!response.ok)throw Error();
		return response.json();
	});
})();
