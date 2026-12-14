const fs=require('fs'),z=require('zlib'),b=fs.readFileSync('output/aoi-coffee.mov'),u=p=>b.readUInt32BE(p)
let i=0
function check(a,l){for(let p=a;p<l;p+=u(p)){let k=b.toString('ascii',p+4,p+8);if(!u(p)||p+u(p)>l)throw Error(k)
if(['moov','trak','mdia','minf','stbl'].includes(k))check(p+8,p+u(p))
if(k=='mdhd')console.log('seconds',u(p+24)/u(p+20))
if(k=='stco'&&u(p+12)==720)for(let j=0;j<720;j++){let o=u(p+16+4*j)
if(u(o+16)!=1920||u(o+20)!=1080||b.toString('ascii',o+1,o+4)!='PNG')throw Error(j)
let len=u(o+33),s=b.subarray(o+41,o+41+len)
if(z.crc32(b.subarray(o+37,o+41+len))!==u(o+41+len))throw Error(j)
if(j%48==24&&z.inflateSync(s).length!=5761*1080)throw Error(j)
i++}
if(k=='stco'&&u(p+12)==1)console.log('audio bytes',u(b.indexOf('stco')+12)-u(p+16))
}}
check(0,b.length);console.log('frames',i)
